import test from 'node:test'
import assert from 'node:assert/strict'
import { allAvailablePermissions, canCreateRole, selectedPermissions, toggleAllPermissions, togglePermission } from './rolePermissions.ts'

const modules = { A: ['view_reports', 'manage_reports'], B: ['view_datasets', 'manage_reports'] }
const available = ['manage_reports', 'view_datasets', 'view_reports']

test('allAvailablePermissions unions modules uniquely', () => {
  assert.deepEqual(allAvailablePermissions(modules), available)
})

test('individual permission selection toggles one at a time', () => {
  assert.deepEqual(togglePermission([], 'view_reports'), ['view_reports'])
  assert.deepEqual(togglePermission(['view_reports', 'view_datasets'], 'view_reports'), ['view_datasets'])
})

test('Select All selects every available permission', () => {
  assert.deepEqual(toggleAllPermissions(['view_reports'], available), available)
  assert.deepEqual(toggleAllPermissions([], available), available)
})

test('Deselect All clears every permission', () => {
  assert.deepEqual(toggleAllPermissions(available, available), [])
  assert.deepEqual(toggleAllPermissions([...available, 'unknown'], available), [])
})

test('all-selected state stays accurate after manual changes', () => {
  assert.deepEqual(selectedPermissions(['view_reports', 'unknown'], available), ['view_reports'])
  assert.deepEqual(togglePermission(available, 'view_reports'), ['manage_reports', 'view_datasets'])
})

test('role creation requires at least one available permission', () => {
  assert.equal(canCreateRole([], available), false)
  assert.equal(canCreateRole(['unknown'], available), false)
  assert.equal(canCreateRole(['view_reports'], available), true)
})
