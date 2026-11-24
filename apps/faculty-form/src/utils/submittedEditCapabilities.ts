import type { CourseItem } from '@/store/courseReservesStore';

export type ItemEditCapability = 'edit' | 'delete';

type ItemEditPermission = {
  id?: string;
  backendItemId?: string;
  capabilities?: Partial<NonNullable<CourseItem['capabilities']>>;
};

export function canEditItem(
  requestCanEdit: boolean,
  item: ItemEditPermission,
  capability: ItemEditCapability
): boolean {
  if (!requestCanEdit) return false;
  if (!item.backendItemId) return true;
  return item.capabilities?.[capability] === true;
}
