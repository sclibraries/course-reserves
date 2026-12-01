import type { CourseItem } from '@/store/courseReservesStore';

export type ItemEditCapability = 'edit' | 'delete' | 'reorder' | 'move';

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

export function getItemMessageResourceId(item: Pick<CourseItem, 'backendKind' | 'backendItemId'>): number | undefined {
  return item.backendKind === 'new' ? Number(item.backendItemId) : undefined;
}
