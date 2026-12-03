import type { CourseItem, CourseReserve } from '@/store/courseReservesStore';
import { move, moveOutOfFolder, moveTo, type ListLayoutState, type MoveTarget } from '@/utils/listLayout';
import { canEditItem } from './submittedEditCapabilities';
import { findFolderByName } from './folderNames';

export const REQUEST_EDIT_ERROR = 'This request can no longer be edited.';
export const AMBIGUOUS_FOLDER_ERROR = 'The library needs to tidy this folder. To change it, send a message.';

export interface ItemControlState {
  canDrag: boolean;
  dragRefusal?: string;
  canMoveUp: boolean;
  canMoveDown: boolean;
  moveOutRefusal?: string;
  addFolderIds: string[];
  reorderOnlyIn?: string;
}

export function dropAllowed(
  layout: ListLayoutState,
  activeId: string,
  target: MoveTarget,
  requestCanEdit: boolean,
): boolean {
  return layoutChangeAllowed(
    layout,
    moveTo(layout, activeId, target),
    activeId,
    requestCanEdit,
  );
}

function layoutChangeAllowed(
  layout: ListLayoutState,
  after: ListLayoutState,
  itemId: string,
  requestCanEdit: boolean,
): boolean {
  return after !== layout && !layoutChangeRefusal(layout, after, itemId, requestCanEdit);
}

export function itemControlState(
  layout: ListLayoutState,
  itemId: string,
  requestCanEdit: boolean,
): ItemControlState {
  const item = layout.items.find((candidate) => candidate.id === itemId);
  if (!item) return { canDrag: false, canMoveUp: false, canMoveDown: false, addFolderIds: [] };

  const canDrag = canEditItem(requestCanEdit, item, 'move') || canEditItem(requestCanEdit, item, 'reorder');
  let dragRefusal: string | undefined;
  if (!canDrag) dragRefusal = requestCanEdit ? itemMoveError(item) : REQUEST_EDIT_ERROR;
  const canMoveInDirection = (direction: 'up' | 'down') => layoutChangeAllowed(
    layout,
    move(layout, itemId, direction),
    itemId,
    requestCanEdit,
  );
  const canMoveUp = canMoveInDirection('up');
  const canMoveDown = canMoveInDirection('down');
  const afterMoveOut = moveOutOfFolder(layout, itemId);
  const moveOutRefusal = afterMoveOut === layout
    ? undefined
    : layoutChangeRefusal(layout, afterMoveOut, itemId, requestCanEdit);
  const addFolderIds = layout.folders
    .filter((folder) => folder.id !== item.folderId && dropAllowed(
      layout,
      itemId,
      { intoFolder: folder.id },
      requestCanEdit,
    ))
    .map((folder) => folder.id);
  const reorderOnlyIn = !canEditItem(requestCanEdit, item, 'move') && (canMoveUp || canMoveDown)
    ? layout.folders.find((folder) => folder.id === item.folderId)?.title ?? 'the list'
    : undefined;

  return { canDrag, dragRefusal, canMoveUp, canMoveDown, moveOutRefusal, addFolderIds, reorderOnlyIn };
}

export function layoutChangeRefusal(
  before: ListLayoutState,
  after: ListLayoutState,
  movedId: string,
  requestCanEdit: boolean
): string | undefined {
  if (!requestCanEdit) return REQUEST_EDIT_ERROR;

  for (const item of before.items) {
    const updatedItem = after.items.find((candidate) => candidate.id === item.id);
    if (!updatedItem) continue;

    const previousContainer = item.folderId;
    const nextContainer = updatedItem.folderId;
    if (previousContainer === nextContainer) continue;

    if (isAmbiguousFolder(before, previousContainer) || isAmbiguousFolder(after, nextContainer)) {
      return AMBIGUOUS_FOLDER_ERROR;
    }
    if (!canEditItem(requestCanEdit, updatedItem, 'move')) {
      return itemMoveError(updatedItem);
    }
  }

  const item = before.items.find((candidate) => candidate.id === movedId);
  const updatedItem = after.items.find((candidate) => candidate.id === movedId);
  if (!item || !updatedItem || item.folderId !== updatedItem.folderId) return undefined;
  if (itemPosition(before, item) === itemPosition(after, updatedItem)) return undefined;

  if (isAmbiguousFolder(before, item.folderId)) return AMBIGUOUS_FOLDER_ERROR;
  if (!canEditItem(requestCanEdit, updatedItem, 'reorder')) {
    return item.lock?.reason || `"${item.title}" can no longer be reordered.`;
  }
  return undefined;
}

export function folderChangeRefusal(
  reserve: CourseReserve,
  folderId: string,
  requestCanEdit: boolean
): string | undefined {
  if (!requestCanEdit) return reserve.lockReason || REQUEST_EDIT_ERROR;

  const folder = reserve.folders.find((candidate) => candidate.id === folderId);
  if (!folder) return 'This folder is no longer in this request.';
  if (folder.ambiguous) return AMBIGUOUS_FOLDER_ERROR;

  const duplicate = findFolderByName(reserve.folders, folder.title, folder.id);
  if (duplicate) return `A folder named "${duplicate.title}" already exists.`;

  for (const itemId of folder.itemIds) {
    const item = reserve.items.find((candidate) => candidate.id === itemId);
    if (item && !canEditItem(requestCanEdit, item, 'move')) return itemMoveError(item);
  }
  return undefined;
}

function isAmbiguousFolder(state: ListLayoutState, folderId?: string): boolean {
  return Boolean(folderId && state.folders.find((folder) => folder.id === folderId)?.ambiguous);
}

function itemPosition(state: ListLayoutState, item: CourseItem): number {
  if (item.folderId) {
    return state.folders.find((folder) => folder.id === item.folderId)?.itemIds.indexOf(item.id) ?? -1;
  }
  return state.layout.findIndex((entry) => entry.kind === 'item' && entry.id === item.id);
}

function itemMoveError(item: CourseItem): string {
  return item.lock?.reason || `"${item.title}" can no longer be moved.`;
}
