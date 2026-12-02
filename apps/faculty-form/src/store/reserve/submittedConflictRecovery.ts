import { buildSubmittedSave } from '@/handlers/submittedSavePayload';
import { SUBMITTED_EDITABLE_ITEM_FIELDS } from '@/handlers/submittedSaveFields';
import {
  folderIdentity,
  folderKey,
  folderReference,
  itemKey,
  itemReference,
  type SubmittedSaveFolder,
  type SubmittedSaveItem,
  type SubmittedSaveState,
} from '@/handlers/submittedSaveOrder';
import type {
  SubmittedSaveConflict,
  SubmittedSaveItemConflict,
  SubmittedSaveItemChanges,
  SubmittedSaveOperation,
} from '@/handlers/submittedSaveTypes';
import { adoptSubmittedServerReserve, getSubmittedSaveStates } from './submittedEditSession';
import type { CourseItem, CourseReserve } from './types';

export type SubmittedConflictRestore = {
  kind: 'item' | 'folder';
  title: string;
  removed: boolean;
};

type Content = Pick<SubmittedSaveState, 'items' | 'folders' | 'layout'>;
type SaveStates = ReturnType<typeof getSubmittedSaveStates>;
type RecoveryResult = { kind: 'recovered'; reserve: CourseReserve; restored: SubmittedConflictRestore[]; reorder: string[] }
  | { kind: 'unresolved' };
type RestoreSets = {
  items: Set<string>;
  folders: Set<string>;
  restored: Map<string, SubmittedConflictRestore>;
};
function findItem(items: readonly SubmittedSaveItem[], kind: string, id: number): SubmittedSaveItem | undefined {
  return items.find((item) => {
    const reference = itemReference(item);
    return 'kind' in reference && reference.kind === kind && reference.id === id;
  });
}

const findFolder = (folders: readonly SubmittedSaveFolder[], id: number) =>
  folders.find((folder) => folderIdentity(folder) === String(id));
function findFolderByReference(folders: readonly SubmittedSaveFolder[], reference: { id: number } | { client_key: string }) {
  return folders.find((folder) => {
    const candidate = folderReference(folder);
    return 'client_key' in reference
      ? 'client_key' in candidate && candidate.client_key === reference.client_key
      : 'id' in candidate && candidate.id === reference.id;
  });
}

function collectRestores(
  baseline: SubmittedSaveState,
  server: CourseReserve,
  conflict: Extract<SubmittedSaveConflict, { error_code: 'item_locked' }>,
): RestoreSets | null {
  const serverItems = server.items;
  const serverFolders = server.folders;
  const knownItems = [...baseline.items, ...serverItems];
  const knownFolders = [...baseline.folders, ...serverFolders];
  const result: RestoreSets = { items: new Set(), folders: new Set(), restored: new Map() };

  const addItem = (entry: SubmittedSaveItemConflict) => {
    const known = findItem(knownItems, entry.kind, entry.id);
    if (!known) return false;
    const key = itemKey(known);
    result.items.add(key);
    result.restored.set(key, { kind: 'item', title: entry.title, removed: !findItem(serverItems, entry.kind, entry.id) });
    return true;
  };

  for (const item of conflict.conflicts) if (!addItem(item)) return null;
  for (const folder of conflict.folder_conflicts) {
    const known = findFolder(knownFolders, folder.folder_id);
    if (!known) return null;
    const key = folderKey(known);
    const onServer = findFolder(serverFolders, folder.folder_id);
    result.folders.add(key);
    result.restored.set(key, { kind: 'folder', title: folder.name, removed: !onServer });
    for (const item of folder.items) if (!addItem(item)) return null;
  }
  return result;
}
function removeItem(reserve: CourseReserve, id: string): CourseItem | undefined {
  const item = reserve.items.find((candidate) => candidate.id === id);
  reserve.items = reserve.items.filter((candidate) => candidate.id !== id);
  reserve.folders = reserve.folders.map((folder) => ({ ...folder, itemIds: folder.itemIds.filter((itemId) => itemId !== id) }));
  reserve.layout = reserve.layout.filter((entry) => entry.kind !== 'item' || entry.id !== id);
  return item;
}

function placeItem(reserve: CourseReserve, item: CourseItem, folderId?: string): void {
  const folder = folderId ? reserve.folders.find((candidate) => candidate.id === folderId) : undefined;
  const placed = { ...item, folderId: folder?.id };
  reserve.items.push(placed);
  if (folder) reserve.folders = reserve.folders.map((candidate) => candidate.id === folder.id
    ? { ...candidate, itemIds: [...candidate.itemIds, placed.id] } : candidate);
  else reserve.layout.push({ kind: 'item', id: placed.id });
}

function changeItem(serverItem: CourseItem, localItem: CourseItem, changes: SubmittedSaveItemChanges): CourseItem {
  const updated = { ...serverItem };
  for (const [field, wireField] of Object.entries(SUBMITTED_EDITABLE_ITEM_FIELDS) as [
    keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS,
    (typeof SUBMITTED_EDITABLE_ITEM_FIELDS)[keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS],
  ][]) {
    if (Object.prototype.hasOwnProperty.call(changes, wireField)) {
      Object.assign(updated, { [field]: localItem[field] });
    }
  }
  return updated;
}
function deleteFolder(reserve: CourseReserve, folderId: string): void {
  const folder = reserve.folders.find((candidate) => candidate.id === folderId);
  if (!folder) return;
  const memberIds = [...folder.itemIds];
  reserve.folders = reserve.folders.filter((candidate) => candidate.id !== folderId);
  reserve.layout = reserve.layout.filter((entry) => entry.kind !== 'folder' || entry.id !== folderId);
  reserve.items = reserve.items.map((item) => memberIds.includes(item.id) ? { ...item, folderId: undefined } : item);
  reserve.layout.push(...memberIds.map((id) => ({ kind: 'item' as const, id })));
}

function rootKeys(state: Content): string[] {
  const items = new Map(state.items.map((item) => [item.id, item]));
  const folders = new Map(state.folders.map((folder) => [folder.id, folder]));
  return state.layout.map(({ kind, id }) => kind === 'item'
    ? itemKey(items.get(id)!)
    : folderKey(folders.get(id)!));
}
function folderItemKeys(state: Content, folder: SubmittedSaveFolder): string[] {
  const items = new Map(state.items.map((item) => [item.id, item]));
  return folder.itemIds.map((id) => itemKey(items.get(id)!));
}

const sameMembers = (left: string[], right: string[]) =>
  left.length === right.length && left.every((key) => right.includes(key));
function applyOrders(
  local: SubmittedSaveState,
  server: CourseReserve,
  operations: SubmittedSaveOperation[],
  errorCode: SubmittedSaveConflict['error_code'],
): string[] {
  const reorder: string[] = [];
  const localContent: Content = local;
  const serverContent: Content = server;
  for (const operation of operations) {
    if (operation.op === 'reorder_root') {
      if (errorCode === 'order_stale' || !sameMembers(rootKeys(serverContent), rootKeys(localContent))) {
        reorder.push('root');
        continue;
      }
      const items = new Map(server.items.map((item) => [itemKey(item), item.id]));
      const folders = new Map(server.folders.map((folder) => [folderKey(folder), folder.id]));
      server.layout = local.layout.map(({ kind, id }) => ({
        kind,
        id: kind === 'item' ? items.get(itemKey(local.items.find((item) => item.id === id)!))!
          : folders.get(folderKey(local.folders.find((folder) => folder.id === id)!))!,
      }));
    } else if (operation.op === 'reorder_folder') {
      const localFolder = findFolderByReference(local.folders, operation.folder);
      if (!localFolder) continue;
      const serverFolder = findFolderByReference(server.folders, operation.folder);
      const title = serverFolder?.title ?? localFolder.title;
      const localKeys = folderItemKeys(localContent, localFolder);
      const serverKeys = serverFolder ? folderItemKeys(serverContent, serverFolder) : [];
      if (errorCode === 'order_stale' || !serverFolder || !sameMembers(serverKeys, localKeys)) {
        reorder.push(title);
        continue;
      }
      const items = new Map(server.items.map((item) => [itemKey(item), item.id]));
      server.folders = server.folders.map((folder) => folder.id === serverFolder.id
        ? {
          ...folder,
          itemIds: localFolder.itemIds.map((id) => items.get(itemKey(local.items.find((item) => item.id === id)!))!),
        }
        : folder);
    }
  }
  return reorder;
}

function rememberMissingItem(states: Pick<SaveStates, 'baseline'>, sets: RestoreSets, server: CourseReserve,
  kind: string, id: number): void {
  const previous = findItem(states.baseline.items, kind, id);
  const key = previous && itemKey(previous);
  if (key && !findItem(server.items, kind, id) && !sets.restored.has(key)) {
    sets.restored.set(key, { kind: 'item', title: previous.title, removed: true });
  }
}
function rememberMissingFolder(states: Pick<SaveStates, 'baseline'>, sets: RestoreSets, server: CourseReserve,
  id: number): void {
  const previous = findFolder(states.baseline.folders, id);
  const key = previous && folderKey(previous);
  if (key && !findFolder(server.folders, id) && !sets.restored.has(key)) {
    sets.restored.set(key, { kind: 'folder', title: previous.title, removed: true });
  }
}

export function recoverSubmittedConflict(
  local: CourseReserve,
  server: CourseReserve,
  conflict: SubmittedSaveConflict,
): RecoveryResult {
  const states = getSubmittedSaveStates(local);
  const payload = buildSubmittedSave(states.baseline, states.current);
  const sets = conflict.error_code === 'item_locked'
    ? collectRestores(states.baseline, server, conflict)
    : { items: new Set<string>(), folders: new Set<string>(), restored: new Map<string, SubmittedConflictRestore>() };
  if (!sets) return { kind: 'unresolved' };
  const result: CourseReserve = {
    ...server,
    submittedBaseline: undefined,
    items: server.items.map((item) => ({ ...item })),
    folders: server.folders.map((folder) => ({ ...folder, itemIds: [...folder.itemIds] })),
    layout: server.layout.map((entry) => ({ ...entry })),
  };
  if (payload.submission?.course_title !== undefined) result.courseTitle = payload.submission.course_title;
  if (payload.submission?.submission_notes !== undefined) result.submissionNotes = payload.submission.submission_notes;
  if (payload.submission?.needed_by_date !== undefined) result.neededByDate = payload.submission.needed_by_date;
  const localItems = new Map(states.current.items.map((item) => [item.id, item]));
  const localFolders = new Map(local.folders.map((folder) => [folder.id, folder]));
  const orderOperations = payload.operations.filter((operation) => (
    operation.op === 'reorder_root' || operation.op === 'reorder_folder'
  ));
  for (const operation of payload.operations) {
    if (operation.op === 'change_item' || operation.op === 'move_item' || operation.op === 'delete_item') {
      const item = findItem(result.items, operation.kind, operation.id);
      if (!item) {
        rememberMissingItem(states, sets, server, operation.kind, operation.id);
        continue;
      }
      if (sets.items.has(itemKey(item))) continue;

      if (operation.op === 'change_item') {
        const localItem = findItem(states.current.items, operation.kind, operation.id);
        if (localItem) {
          result.items = result.items.map((candidate) => candidate.id === item.id
            ? changeItem(candidate, localItem, operation.changes)
            : candidate);
        }
      } else if (operation.op === 'move_item') {
        const folder = operation.to_folder ? findFolderByReference(result.folders, operation.to_folder) : undefined;
        if (operation.to_folder && !folder) {
          if ('id' in operation.to_folder) rememberMissingFolder(states, sets, server, operation.to_folder.id);
          continue;
        }
        const moved = removeItem(result, item.id);
        if (moved) placeItem(result, moved, folder?.id);
      } else {
        removeItem(result, item.id);
      }
      continue;
    }
    if (operation.op === 'create_folder') {
      const folder = localFolders.get(operation.client_key);
      if (folder) {
        result.folders.push({ ...folder, itemIds: [] });
        result.layout.push({ kind: 'folder', id: folder.id });
      }
    } else if (operation.op === 'create_item') {
      const item = localItems.get(operation.client_key);
      if (item) {
        const folder = operation.folder ? findFolderByReference(result.folders, operation.folder) : undefined;
        placeItem(result, item, folder?.id);
      }
    } else if (operation.op === 'rename_folder') {
      const folder = findFolder(result.folders, operation.id);
      if (!folder) {
        rememberMissingFolder(states, sets, server, operation.id);
      } else if (!sets.folders.has(folderKey(folder))) {
        const localFolder = findFolder(states.current.folders, operation.id);
        if (localFolder) {
          result.folders = result.folders.map((candidate) => candidate.id === folder.id
            ? { ...candidate, title: localFolder.title }
            : candidate);
        }
      }
    } else if (operation.op === 'delete_folder') {
      const folder = findFolder(result.folders, operation.id);
      if (!folder) {
        rememberMissingFolder(states, sets, server, operation.id);
      } else if (!sets.folders.has(folderKey(folder))) {
        deleteFolder(result, folder.id);
      }
    }
  }
  const reorder = applyOrders(states.current, result, orderOperations, conflict.error_code);
  const serverBaseline = adoptSubmittedServerReserve(server).submittedBaseline;
  return {
    kind: 'recovered',
    reserve: { ...result, submittedBaseline: serverBaseline },
    restored: [...sets.restored.values()],
    reorder,
  };
}
