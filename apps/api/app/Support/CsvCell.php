<?php

namespace App\Support;

class CsvCell
{
    public static function sanitize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            $string = (string) $value;
        } elseif ($value instanceof \Stringable) {
            $string = (string) $value;
        } else {
            $encoded = json_encode($value);
            $string = $encoded === false ? '' : $encoded;
        }

        // Spreadsheet apps may ignore leading whitespace/control bytes before interpreting a formula.
        $trimmed = preg_replace('/^[\s\x00-\x1F\x7F]+/', '', $string) ?? '';
        if (! is_numeric($string) && preg_match('/^[=+\-@\t\r]/', $trimmed)) {
            return "'".$string;
        }

        return $string;
    }
}
