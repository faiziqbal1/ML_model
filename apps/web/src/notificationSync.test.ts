import test from 'node:test'
import assert from 'node:assert/strict'
import { addNotificationsChangedListener, NOTIFICATIONS_CHANGED_EVENT, notifyNotificationsChanged } from './notificationSync.ts'

test('notifications-changed listeners fire immediately after a successful mutation', () => {
  const target = new EventTarget()
  let calls = 0
  const remove = addNotificationsChangedListener(target, () => { calls += 1 })
  target.dispatchEvent(new Event(NOTIFICATIONS_CHANGED_EVENT))
  assert.equal(calls, 1)
  notifyNotificationsChanged(target)
  assert.equal(calls, 2)
  remove()
  notifyNotificationsChanged(target)
  assert.equal(calls, 2)
})
