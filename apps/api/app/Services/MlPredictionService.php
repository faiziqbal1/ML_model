<?php

namespace App\Services;

use App\Exceptions\MlPredictionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class MlPredictionService
{
    public function modelMetadata(string $modelId): array
    {
        try {
            $response = $this->client()->get($this->baseUrl().'/models/'.$modelId);
        } catch (ConnectionException) {
            throw new MlPredictionException('Unable to connect to the ML service.');
        }

        $data = $this->decodeResponse($response);
        if (
            ($data['model_id'] ?? null) !== $modelId
            || ! is_array($data['feature_schema'] ?? null)
            || (isset($data['supports_probabilities']) && ! is_bool($data['supports_probabilities']))
        ) {
            throw new MlPredictionException('ML service returned invalid model metadata.');
        }

        $names = [];
        foreach ($data['feature_schema'] as $feature) {
            if (! is_array($feature)
                || ! isset($feature['name'])
                || ! is_string($feature['name'])
                || trim($feature['name']) === ''
                || ! in_array($feature['type'] ?? null, ['number', 'category'], true)) {
                throw new MlPredictionException('ML service returned invalid model metadata.');
            }
            $names[] = $feature['name'];
        }
        if ($data['feature_schema'] === [] || count($names) !== count(array_unique($names))) {
            throw new MlPredictionException('ML service returned invalid model metadata.');
        }

        return $data;
    }

    public function predict(string $modelId, UploadedFile $file): array
    {
        $contents = file_get_contents($file->getRealPath());
        if (! is_string($contents)) {
            throw new MlPredictionException('The prediction CSV could not be read.', 422);
        }

        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));

        try {
            $response = $this->client()
                ->attach('input_file', $contents, $filename)
                ->post($this->baseUrl().'/predict', ['model_id' => $modelId]);
        } catch (ConnectionException) {
            throw new MlPredictionException('Unable to connect to the ML service.');
        }

        $data = $this->decodeResponse($response);
        if (! $this->isValidPredictionResponse($data, $modelId)) {
            throw new MlPredictionException('ML service returned invalid prediction results.');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function isValidPredictionResponse(array $data, string $modelId): bool
    {
        if (($data['model_id'] ?? null) !== $modelId
            || ! is_int($data['row_count'] ?? null)
            || $data['row_count'] < 0
            || ! is_array($data['predictions'] ?? null)
            || count($data['predictions']) !== $data['row_count']
            || ! is_array($data['metadata'] ?? null)) {
            return false;
        }

        $supportsProbabilities = ($data['metadata']['supports_probabilities'] ?? false) === true;
        $expectedClassSet = null;
        foreach ($data['predictions'] as $index => $prediction) {
            if (! is_array($prediction)
                || ! array_key_exists('prediction', $prediction)
                || ! is_int($prediction['row'] ?? null)
                || $prediction['row'] !== $index + 1
                || (array_key_exists('original', $prediction) && ! $this->isValidOriginal($prediction['original']))
                || ! array_key_exists('probabilities', $prediction)
                || ! $this->isValidPredictionValue($prediction['prediction'])
                || ! $this->isValidProbabilities($prediction['probabilities'])
                || ($supportsProbabilities && $prediction['probabilities'] === null)
                || (! $supportsProbabilities && $prediction['probabilities'] !== null)) {
                return false;
            }

            if ($supportsProbabilities && is_array($prediction['probabilities'])) {
                $classSet = array_map(
                    fn (mixed $item): string => json_encode($item['class'], JSON_THROW_ON_ERROR),
                    $prediction['probabilities'],
                );
                sort($classSet, SORT_STRING);
                if ($expectedClassSet === null) {
                    $expectedClassSet = $classSet;
                } elseif ($classSet !== $expectedClassSet) {
                    return false;
                }
            }
        }

        $metadata = $data['metadata'];
        if (! array_key_exists('feature_schema', $metadata)
            || ! $this->isValidFeatureSchema($metadata['feature_schema'])
            || (isset($metadata['supports_probabilities']) && ! is_bool($metadata['supports_probabilities']))
            || (isset($metadata['ignored_columns']) && ! $this->isStringList($metadata['ignored_columns']))
            || (isset($metadata['input_columns']) && ! $this->isStringList($metadata['input_columns']))) {
            return false;
        }

        return true;
    }

    private function isValidPredictionValue(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return ! is_float($value) || is_finite($value);
        }

        return false;
    }

    private function isValidOriginal(mixed $original): bool
    {
        if (! is_array($original)) {
            return false;
        }
        foreach ($original as $key => $value) {
            if (! is_string($key) || ! $this->isValidPredictionValue($value)) {
                return false;
            }
        }

        return true;
    }

    private function isValidProbabilities(mixed $probabilities): bool
    {
        if ($probabilities === null) {
            return true;
        }
        if (! is_array($probabilities)) {
            return false;
        }
        $probabilitySum = 0.0;
        foreach ($probabilities as $item) {
            if (! is_array($item)
                || ! array_key_exists('class', $item)
                || ! $this->isValidPredictionValue($item['class'])
                || ! isset($item['probability'])
                || ! is_numeric($item['probability'])
                || ! is_finite((float) $item['probability'])
                || (float) $item['probability'] < 0
                || (float) $item['probability'] > 1) {
                return false;
            }
            $probabilitySum += (float) $item['probability'];
        }

        // Python `predict_proba` emits a complete class distribution per row.
        return $probabilities !== [] && abs($probabilitySum - 1.0) <= 1e-6;
    }

    private function isValidFeatureSchema(mixed $schema): bool
    {
        if (! is_array($schema) || $schema === []) {
            return false;
        }
        $names = [];
        foreach ($schema as $feature) {
            if (! is_array($feature)
                || ! isset($feature['name'])
                || ! is_string($feature['name'])
                || trim($feature['name']) === ''
                || ! in_array($feature['type'] ?? null, ['number', 'category'], true)) {
                return false;
            }
            $names[] = $feature['name'];
        }

        return count($names) === count(array_unique($names));
    }

    /** @param array<int, mixed>|mixed $values */
    private function isStringList(mixed $values): bool
    {
        if (! is_array($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! is_string($value)) {
                return false;
            }
        }

        return true;
    }

    private function safePythonErrorMessage(mixed $detail): string
    {
        if (! is_string($detail)) {
            return 'ML service rejected the prediction request.';
        }
        $message = trim($detail);
        if ($message === '' || strlen($message) > 500) {
            return 'ML service rejected the prediction request.';
        }
        // Reject secrets, parser internals, paths, traces, artifacts, and internal implementation details.
        $unsafe = ['file://', 'storage/', 'artifact/', 'artifacts/', 'joblib', 'pickle', 'unpicklingerror', 'traceback', 'stack trace', 'parser error', 'sqlstate', 'secret', 'token', 'password', '/home/', '/tmp/', '/var/', '/app/', 'c:\\', 'c:/', '\\'];
        foreach ($unsafe as $needle) {
            if (stripos($message, $needle) !== false) {
                return 'ML service rejected the prediction request.';
            }
        }
        if (false && preg_match('/(?:^|[\\s"\'(\/])(?:[A-Za-z]:[\\\/]|\/|\\\\|file:\\\/\\\/|storage\\\/|artifacts?[\\\/]|joblib|pickle|UnpicklingError|Traceback|stack trace|parser error|sqlstate|secret|token|password|\/home\\\/|\/tmp\\\/|\/var\\\/|\/app\\\/)/i', $message) === 1) {
            return 'ML service rejected the prediction request.';
        }

        return $message;
    }

    private function client(): PendingRequest
    {
        $token = config('services.ml.token');
        if (! is_string($token) || $token === '') {
            throw new MlPredictionException('ML service authentication is not configured.', 503);
        }

        $timeout = (int) config(
            'services.ml.prediction_timeout_seconds',
            config('services.ml.timeout_seconds', 600),
        );

        return Http::connectTimeout(10)
            ->timeout($timeout)
            ->acceptJson()
            ->withToken($token);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.ml.url'), '/');
    }

    private function decodeResponse(Response $response): array
    {
        $data = $response->json();
        if (! $response->successful()) {
            // Python details may contain parser messages/paths; expose only safe fixed text.
            $detail = is_array($data) ? data_get($data, 'detail') : null;
            $message = $this->safePythonErrorMessage($detail);
            $status = match ($response->status()) {
                404, 413, 422 => $response->status(),
                default => 502,
            };

            throw new MlPredictionException($message, $status);
        }

        if (! is_array($data)) {
            throw new MlPredictionException('ML service returned an invalid response.');
        }

        return $data;
    }
}
