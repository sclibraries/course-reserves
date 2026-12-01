import { notify } from '@/services/notify';
import { useReserveStore, type CourseFolder, type CourseReserve } from '@/store/courseReservesStore';
import { getLayoutState } from '@/store/reserve/layoutState';
import { addFolder, deleteFolder as deleteFolderLayout, move, moveOutOfFolder, moveTo, type ListLayoutState, type MoveTarget } from '@/utils/listLayout';
import { folderChangeRefusal, layoutChangeRefusal } from '@/utils/submittedLayoutChecks';

interface UseEditorStructureActionsOptions {
  reserveId: string;
  getCurrentReserve: () => CourseReserve | undefined;
  requestCanEdit: (reserve: CourseReserve | undefined) => boolean;
  requestEditError: (reserve: CourseReserve | undefined) => string;
  markChanged: () => void;
}

export function useEditorStructureActions({
  reserveId,
  getCurrentReserve,
  requestCanEdit,
  requestEditError,
  markChanged,
}: UseEditorStructureActionsOptions) {
  const applyStructureChange = (
    movedId: string,
    makeAfter: (before: ListLayoutState) => ListLayoutState,
    apply: () => boolean,
    folderChangeId?: string,
  ): boolean => {
    const currentReserve = getCurrentReserve();
    if (!currentReserve) {
      notify.error(requestEditError(currentReserve));
      return false;
    }
    const canEditRequest = requestCanEdit(currentReserve);
    const before = getLayoutState(currentReserve);
    const after = makeAfter(before);
    if (after === before) return false;

    const refusal = folderChangeId
      ? folderChangeRefusal(currentReserve, folderChangeId, canEditRequest)
      : layoutChangeRefusal(before, after, movedId, canEditRequest);
    if (refusal) {
      notify.error(canEditRequest ? refusal : requestEditError(currentReserve));
      return false;
    }
    if (!apply()) return false;
    markChanged();
    return true;
  };

  const moveItemInList = (_id: string, itemId: string, direction: 'up' | 'down'): boolean => applyStructureChange(
    itemId,
    (before) => move(before, itemId, direction),
    () => useReserveStore.getState().moveItemInList(reserveId, itemId, direction),
  );

  const wrappedCreateFolder = (_id: string, title: string): string => {
    let createdId = '';
    const didCreate = applyStructureChange('__new-folder-preview__', (before) => {
      let previewId = '__new-folder-preview__';
      while (before.folders.some((folder) => folder.id === previewId)) previewId += '-';
      return addFolder(before, { id: previewId, title, isOpen: true, itemIds: [] });
    }, () => {
      createdId = useReserveStore.getState().createFolder(reserveId, title);
      return Boolean(createdId);
    });
    return didCreate ? createdId : '';
  };

  const wrappedUpdateFolder = (
    _id: string,
    folderId: string,
    updates: Partial<Pick<CourseFolder, 'title' | 'description' | 'isOpen'>>,
  ): boolean => applyStructureChange(folderId, (before) => {
    const folder = before.folders.find((candidate) => candidate.id === folderId);
    if (!folder || Object.entries(updates).every(([key, value]) => folder[key as keyof CourseFolder] === value)) return before;
    return {
      ...before,
      folders: before.folders.map((candidate) => candidate.id === folderId ? { ...candidate, ...updates } : candidate),
    };
  }, () => {
    useReserveStore.getState().updateFolder(reserveId, folderId, updates);
    return true;
  }, folderId);

  const wrappedDeleteFolder = (_id: string, folderId: string): boolean => applyStructureChange(
    folderId,
    (before) => deleteFolderLayout(before, folderId),
    () => {
      useReserveStore.getState().deleteFolder(reserveId, folderId);
      return true;
    },
    folderId,
  );

  const wrappedMoveTo = (_id: string, itemId: string, target: MoveTarget): boolean => applyStructureChange(
    itemId,
    (before) => moveTo(before, itemId, target),
    () => {
      useReserveStore.getState().moveTo(reserveId, itemId, target);
      return true;
    },
  );

  const wrappedAddItemToFolder = (_id: string, folderId: string, itemId: string): boolean => {
    const currentReserve = getCurrentReserve();
    const item = currentReserve?.items.find((candidate) => candidate.id === itemId);
    const folder = currentReserve?.folders.find((candidate) => candidate.id === folderId);
    const didMove = applyStructureChange(itemId, (before) => moveTo(before, itemId, { intoFolder: folderId }), () => {
      useReserveStore.getState().addItemToFolder(reserveId, folderId, itemId);
      return true;
    });
    if (didMove) notify.success(`Moved "${item?.title ?? itemId}" into "${folder?.title ?? folderId}"`);
    return didMove;
  };

  const wrappedRemoveItemFromFolder = (_id: string, itemId: string): boolean => {
    const currentReserve = getCurrentReserve();
    const item = currentReserve?.items.find((candidate) => candidate.id === itemId);
    const folder = currentReserve?.folders.find((candidate) => candidate.itemIds.includes(itemId));
    const didMove = applyStructureChange(itemId, (before) => moveOutOfFolder(before, itemId), () => {
      useReserveStore.getState().removeItemFromFolder(reserveId, itemId);
      return true;
    });
    if (didMove) notify.success(`Moved "${item?.title ?? itemId}" out of "${folder?.title ?? 'folder'}"`);
    return didMove;
  };

  const wrappedMoveItemInFolder = (
    _id: string,
    folderId: string,
    itemId: string,
    direction: 'up' | 'down',
  ): boolean => {
    const didMove = applyStructureChange(itemId, (before) => (
      before.folders.some((folder) => folder.id === folderId && folder.itemIds.includes(itemId))
        ? move(before, itemId, direction)
        : before
    ), () => {
      useReserveStore.getState().moveItemInFolder(reserveId, folderId, itemId, direction);
      return true;
    });
    if (didMove) notify.success(`Item moved ${direction}`);
    return didMove;
  };

  const wrappedMoveFolderPosition = (
    _id: string,
    folderId: string,
    direction: 'up' | 'down',
  ): boolean => {
    const afterMove = (before: ListLayoutState): ListLayoutState => {
      const index = before.layout.findIndex((entry) => entry.kind === 'folder' && entry.id === folderId);
      const target = before.layout[index + (direction === 'up' ? -1 : 1)];
      if (!target) return before;
      return direction === 'up'
        ? moveTo(before, folderId, { before: target.id })
        : moveTo(before, folderId, { after: target.id });
    };
    const didMove = applyStructureChange(folderId, afterMove, () => {
      useReserveStore.getState().moveFolderPosition(reserveId, folderId, direction);
      return true;
    });
    if (didMove) notify.success(`Folder moved ${direction}`);
    return didMove;
  };

  return {
    moveItemInList,
    wrappedCreateFolder,
    wrappedUpdateFolder,
    wrappedDeleteFolder,
    wrappedMoveTo,
    wrappedAddItemToFolder,
    wrappedRemoveItemFromFolder,
    wrappedMoveItemInFolder,
    wrappedMoveFolderPosition,
  };
}
