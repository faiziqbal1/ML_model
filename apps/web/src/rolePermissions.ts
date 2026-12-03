export function allAvailablePermissions(modules: Record<string, string[]>): string[] {
  return [...new Set(Object.values(modules).flat())].sort()
}

export function selectedPermissions(selected: string[], available: string[]): string[] {
  const allowed = new Set(available)
  return selected.filter((p) => allowed.has(p))
}

export function togglePermission(selected: string[], permission: string): string[] {
  return selected.includes(permission) ? selected.filter((p) => p !== permission) : [...selected, permission]
}

export function toggleAllPermissions(selected: string[], available: string[]): string[] {
  const all = allAvailablePermissions({ all: available })
  const currentlyAll = all.length > 0 && all.every((p) => selected.includes(p))
  return currentlyAll ? [] : all
}

export function canCreateRole(selected: string[], available: string[]): boolean {
  return selectedPermissions(selected, available).length > 0
}
