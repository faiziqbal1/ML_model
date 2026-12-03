export const NOTIFICATIONS_CHANGED_EVENT = 'modelforge:notifications-changed'

export function notifyNotificationsChanged(target: EventTarget | null = typeof window === 'undefined' ? null : window): void {
  target?.dispatchEvent(new Event(NOTIFICATIONS_CHANGED_EVENT))
}

export function addNotificationsChangedListener(target: EventTarget, listener: () => void): () => void {
  target.addEventListener(NOTIFICATIONS_CHANGED_EVENT, listener)
  return () => target.removeEventListener(NOTIFICATIONS_CHANGED_EVENT, listener)
}
