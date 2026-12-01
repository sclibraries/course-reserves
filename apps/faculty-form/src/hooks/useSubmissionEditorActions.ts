import type { ItemData } from '@/components/ItemModal';
import { createAddMaterialHandler } from '@/handlers/addMaterialHandler';
import { createItemHandlers } from '@/handlers/itemHandlers';
import { notify } from '@/services/notify';
import { useAddedMaterialsVisitStore } from '@/store/addedMaterialsVisitStore';
import { useReserveStore, type CourseItem, type CourseReserve } from '@/store/courseReservesStore';
import { canEditItem, type ItemEditCapability } from '@/utils/submittedEditCapabilities';

interface UseSubmissionEditorActionsOptions {
  reserveId: string;
  isReadOnly: boolean;
  isSearching: boolean;
  isAddMaterialsPage: boolean;
  defaultFolderId?: string;
  editingItem?: ItemData & { id: string };
  setEditingItem: (item: (ItemData & { id: string }) | undefined) => void;
  setModalOpen: (open: boolean) => void;
  markChanged: () => void;
}

export function useSubmissionEditorActions({
  reserveId,
  isReadOnly,
  isSearching,
  isAddMaterialsPage,
  defaultFolderId,
  editingItem,
  setEditingItem,
  setModalOpen,
  markChanged,
}: UseSubmissionEditorActionsOptions) {
  const getCurrentReserve = () => useReserveStore.getState().reserves.find((reserve) => reserve.id === reserveId);
  const requestCanEdit = (reserve: CourseReserve | undefined) => Boolean(
    reserve && !isReadOnly && reserve.isLocked !== true && reserve.canEdit !== false
  );
  const requestEditError = (reserve: CourseReserve | undefined) => reserve?.lockReason || 'This request can no longer be edited.';
  const ambiguousFolderError = (reserve: CourseReserve | undefined, folderId?: string) => {
    const folder = reserve?.folders.find((candidate) => candidate.id === folderId);
    return folder?.ambiguous ? `Items can't be added to "${folder.title}" because this folder is ambiguous.` : undefined;
  };

  const getGuardedItem = (itemId: string, capability: ItemEditCapability, action: 'edited' | 'deleted' | 'reordered') => {
    const currentReserve = getCurrentReserve();
    const canEditRequest = requestCanEdit(currentReserve);
    if (!canEditRequest) {
      notify.error(requestEditError(currentReserve));
      return undefined;
    }
    const item = currentReserve?.items.find((candidate) => candidate.id === itemId);
    if (!item) {
      notify.error('This item is no longer in this request.');
      return undefined;
    }
    if (!canEditItem(canEditRequest, item, capability)) {
      notify.error(item.lock?.reason || `This item can no longer be ${action}.`);
      return undefined;
    }
    return item;
  };

  const undoAddedMaterial = (itemId: string): boolean => {
    if (!reserveId) return false;
    const currentReserve = getCurrentReserve();
    const item = currentReserve?.items.find((candidate) => candidate.id === itemId);
    if (!item) {
      useAddedMaterialsVisitStore.getState().remove(reserveId, itemId);
      notify.error('This item is no longer in this request.');
      return false;
    }
    if (!deleteItem(reserveId, itemId)) return false;
    useAddedMaterialsVisitStore.getState().remove(reserveId, itemId);
    notify.success(`Removed: ${item.title}`);
    return true;
  };

  const addItem = createAddMaterialHandler({
    reserveId,
    addItem: (id, item) => useReserveStore.getState().addItem(id, item as Omit<CourseItem, 'id'>),
    markChanged,
    defaultFolderId,
    canAdd: (_id, item) => {
      const currentReserve = getCurrentReserve();
      if (!requestCanEdit(currentReserve)) return requestEditError(currentReserve);
      return ambiguousFolderError(currentReserve, item.folderId);
    },
    onAdded: (item) => {
      if (!isAddMaterialsPage || !reserveId) return;
      useAddedMaterialsVisitStore.getState().add(reserveId, { id: item.id, title: item.title });
      notify.success(`Added: ${item.title}`, {
        action: { label: 'Undo', onClick: () => { undoAddedMaterial(item.id); } },
      });
    },
  });

  const updateItem = (id: string, itemId: string, updates: Partial<CourseItem>): boolean => {
    if (id !== reserveId || !getGuardedItem(itemId, 'edit', 'edited')) return false;
    useReserveStore.getState().updateItem(id, itemId, updates);
    markChanged();
    return true;
  };
  const deleteItem = (id: string, itemId: string): boolean => {
    if (id !== reserveId || !getGuardedItem(itemId, 'delete', 'deleted')) return false;
    useReserveStore.getState().deleteItem(id, itemId);
    markChanged();
    return true;
  };
  const moveItemInList = (id: string, itemId: string, direction: 'up' | 'down'): boolean => {
    if (id !== reserveId || !getGuardedItem(itemId, 'reorder', 'reordered')) return false;
    const didMove = useReserveStore.getState().moveItemInList(id, itemId, direction);
    if (didMove) markChanged();
    return didMove;
  };
  const clearAll = (): boolean => {
    const currentReserve = getCurrentReserve();
    const canEditRequest = requestCanEdit(currentReserve);
    if (!canEditRequest) {
      notify.error(requestEditError(currentReserve));
      return false;
    }
    const lockedItem = currentReserve?.items.find((item) => !canEditItem(canEditRequest, item, 'delete'));
    if (lockedItem) {
      notify.error(lockedItem.lock?.reason || `"${lockedItem.title}" can no longer be deleted.`);
      return false;
    }
    useReserveStore.getState().updateReserve(reserveId, { items: [], folders: [], layout: [] });
    markChanged();
    return true;
  };

  const wrappedUpdateReserve = (id: string, updates: Partial<CourseReserve>) => {
    useReserveStore.getState().updateReserve(id, updates);
    markChanged();
  };
  const wrappedCreateFolder = (id: string, title: string, description?: string) => {
    const result = useReserveStore.getState().createFolder(id, title, description);
    markChanged();
    return result;
  };
  const wrappedUpdateFolder = (id: string, folderId: string, updates: Partial<Pick<CourseReserve['folders'][number], 'title' | 'description' | 'isOpen'>>) => {
    useReserveStore.getState().updateFolder(id, folderId, updates);
    markChanged();
  };
  const wrappedDeleteFolder = (id: string, folderId: string) => {
    useReserveStore.getState().deleteFolder(id, folderId);
    markChanged();
  };
  const wrappedMoveTo = (id: string, itemId: string, target: Parameters<ReturnType<typeof useReserveStore.getState>['moveTo']>[2]) => {
    useReserveStore.getState().moveTo(id, itemId, target);
    markChanged();
  };
  const wrappedAddItemToFolder = (id: string, folderId: string, itemId: string) => {
    useReserveStore.getState().addItemToFolder(id, folderId, itemId);
    markChanged();
  };
  const wrappedRemoveItemFromFolder = (id: string, itemId: string) => {
    useReserveStore.getState().removeItemFromFolder(id, itemId);
    markChanged();
  };
  const wrappedMoveItemInFolder = (id: string, folderId: string, itemId: string, direction: 'up' | 'down') => {
    useReserveStore.getState().moveItemInFolder(id, folderId, itemId, direction);
    markChanged();
  };
  const wrappedMoveFolderPosition = (id: string, folderId: string, direction: 'up' | 'down') => {
    useReserveStore.getState().moveFolderPosition(id, folderId, direction);
    markChanged();
  };

  const itemHandlers = createItemHandlers(
    reserveId,
    addItem,
    updateItem,
    deleteItem,
    moveItemInList,
    clearAll,
    isSearching,
    setEditingItem,
    setModalOpen,
  );
  const handleSaveItem = (data: ItemData): boolean => {
    const currentReserve = getCurrentReserve();
    const canEditRequest = requestCanEdit(currentReserve);
    if (!canEditRequest) {
      notify.error(requestEditError(currentReserve));
      return false;
    }
    if (editingItem && !getGuardedItem(editingItem.id, 'edit', 'edited')) return false;
    if (!editingItem) {
      const refusalReason = ambiguousFolderError(currentReserve, defaultFolderId);
      if (refusalReason) {
        notify.error(refusalReason);
        return false;
      }
    }
    return itemHandlers.handleSaveItem(data, editingItem);
  };

  return {
    addItem,
    itemHandlers,
    handleSaveItem,
    updateItem,
    deleteItem,
    moveItemInList,
    wrappedUpdateReserve,
    wrappedCreateFolder,
    wrappedUpdateFolder,
    wrappedDeleteFolder,
    wrappedMoveTo,
    wrappedAddItemToFolder,
    wrappedRemoveItemFromFolder,
    wrappedMoveItemInFolder,
    wrappedMoveFolderPosition,
    undoAddedMaterial,
  };
}
