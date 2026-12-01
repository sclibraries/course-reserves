import { describe, expect, it } from 'vitest';
import { canEditItem } from './submittedEditCapabilities';

describe('canEditItem', () => {
  it.each([
    ['request denies a new item', false, { id: 'local-1' }, 'edit', false],
    ['request denies a server item with permission', false, { backendItemId: '1', capabilities: { edit: true, delete: true } }, 'edit', false],
    ['new browser item uses request permission', true, { id: 'local-1' }, 'delete', true],
    ['server item uses the requested capability', true, { backendItemId: '1', capabilities: { edit: true, delete: false } }, 'edit', true],
    ['server item denies a missing capability', true, { backendItemId: '1', capabilities: { edit: true, delete: false } }, 'delete', false],
    ['server item without capabilities fails closed', true, { backendItemId: '1' }, 'edit', false],
    ['server item uses the reorder capability', true, { backendItemId: '1', capabilities: { edit: true, delete: true, reorder: false } }, 'reorder', false],
    ['server item uses the move capability', true, { backendItemId: '1', capabilities: { edit: true, delete: true, move: false } }, 'move', false],
  ] as const)('%s', (_label, requestCanEdit, item, capability, expected) => {
    expect(canEditItem(requestCanEdit, item, capability)).toBe(expected);
  });
});
