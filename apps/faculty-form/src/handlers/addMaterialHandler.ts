import type { CourseItem } from '@/store/courseReservesStore';
import { notify } from '@/services/notify';

interface AddMaterialHandlerOptions {
  reserveId: string;
  addItem: (reserveId: string, item: Partial<CourseItem>) => CourseItem | false;
  markChanged: () => void;
  onAdded?: (item: CourseItem) => void;
  defaultFolderId?: string;
  canAdd?: (reserveId: string, item: Partial<CourseItem>) => string | undefined;
}

export interface AddMaterialOptions {
  preserveFolder?: boolean;
}

export function createAddMaterialHandler({
  reserveId,
  addItem,
  markChanged,
  onAdded,
  defaultFolderId,
  canAdd,
}: AddMaterialHandlerOptions) {
  return (targetReserveId: string, item: Partial<CourseItem>, options?: AddMaterialOptions): CourseItem | false => {
    if (targetReserveId !== reserveId) return false;
    const normalizedItem: Partial<CourseItem> = {
      ...item,
      title: item.title || 'Untitled',
      materialType: item.materialType || 'other',
      status: item.status || 'draft',
      ...(!options?.preserveFolder && defaultFolderId ? { folderId: defaultFolderId } : {}),
    };
    const refusalReason = canAdd?.(reserveId, normalizedItem);
    if (refusalReason) {
      notify.error(refusalReason);
      return false;
    }
    const addedItem = addItem(reserveId, normalizedItem);
    if (!addedItem) {
      notify.error('This item is already in your reserve list.');
      return false;
    }

    markChanged();
    onAdded?.(addedItem);
    return addedItem;
  };
}
