import type { createSubmittedItemData } from './submittedSaveFields';
import type {
  SubmittedSaveFolderOrderReference,
  SubmittedSaveItemOrderReference,
  SubmittedSaveOperation,
  SubmittedSaveRootOrderEntry,
} from './submittedSaveTypes';

export type SubmittedSaveItem = Parameters<typeof createSubmittedItemData>[0] & {
  backendItemId?: string;
  backendKind?: 'new' | 'reuse';
  folderId?: string;
};

export type SubmittedSaveFolder = {
  id: string;
  backendFolderId?: string;
  title: string;
  itemIds: string[];
  ambiguous?: boolean;
};

export type SubmittedSaveState = {
  courseTitle: string;
  submissionNotes: string | null;
  neededByDate: string | null;
  items: SubmittedSaveItem[];
  folders: SubmittedSaveFolder[];
  layout: { kind: 'item' | 'folder'; id: string }[];
};

type Member = { kind: 'item' | 'folder'; id: string };
type OrderState = { layout: Member[]; folders: { id: string; itemIds: string[]; ambiguous?: boolean }[] };
type ServerItemReference = Exclude<SubmittedSaveItemOrderReference, { client_key: string }>;
type ServerFolderReference = Exclude<SubmittedSaveFolderOrderReference, { client_key: string }>;

function serverId(value: string, subject: string): number {
  const id = Number(value);
  if (!Number.isSafeInteger(id) || id <= 0) throw new Error(`Invalid submitted ${subject} identity: ${value}`);
  return id;
}

function serverItemReference(item: SubmittedSaveItem): ServerItemReference | null {
  if (item.backendItemId == null && item.backendKind == null) return null;
  if (item.backendItemId == null || item.backendKind == null) {
    throw new Error(`Incomplete submitted item identity: ${item.id}`);
  }
  return { kind: item.backendKind, id: serverId(item.backendItemId, `item ${item.id}`) };
}

function serverFolderReference(folder: SubmittedSaveFolder): ServerFolderReference | null {
  return folder.backendFolderId == null ? null : { id: serverId(folder.backendFolderId, `folder ${folder.id}`) };
}

export function itemIdentity(item: SubmittedSaveItem): string | null {
  const reference = serverItemReference(item);
  return reference ? `${reference.kind}:${reference.id}` : null;
}

export function folderIdentity(folder: SubmittedSaveFolder): string | null {
  const reference = serverFolderReference(folder);
  return reference ? String(reference.id) : null;
}

export function itemReference(item: SubmittedSaveItem): SubmittedSaveItemOrderReference {
  return serverItemReference(item) ?? { client_key: item.id };
}

export function folderReference(folder: SubmittedSaveFolder): SubmittedSaveFolderOrderReference {
  return serverFolderReference(folder) ?? { client_key: folder.id };
}

function referenceKey(reference: SubmittedSaveItemOrderReference | SubmittedSaveFolderOrderReference): string {
  if ('client_key' in reference) return `client:${reference.client_key}`;
  return 'kind' in reference ? `server:${reference.kind}:${reference.id}` : `server:${reference.id}`;
}

export function itemKey(item: SubmittedSaveItem): string {
  return `item:${referenceKey(itemReference(item))}`;
}

export function folderKey(folder: SubmittedSaveFolder): string {
  return `folder:${referenceKey(folderReference(folder))}`;
}

function orderState(state: SubmittedSaveState): OrderState {
  const itemsById = new Map(state.items.map((item) => [item.id, item]));
  const foldersById = new Map(state.folders.map((folder) => [folder.id, folder]));
  return {
    layout: state.layout.map(({ kind, id }) => ({
      kind,
      id: kind === 'item' ? itemKey(itemsById.get(id)!) : folderKey(foldersById.get(id)!),
    })),
    folders: state.folders.map((folder) => ({
      id: folderKey(folder),
      itemIds: folder.itemIds.map((id) => itemKey(itemsById.get(id)!)),
      ambiguous: folder.ambiguous,
    })),
  };
}

function getContainerMembers(state: OrderState, folderId: string | null): Member[] {
  if (folderId === null) return state.layout;
  return state.folders.find((folder) => folder.id === folderId)?.itemIds.map((id) => ({ kind: 'item', id })) ?? [];
}

function itemKeyFromReference(reference: SubmittedSaveItemOrderReference): string {
  return `item:${referenceKey(reference)}`;
}

function folderKeyFromReference(reference: SubmittedSaveFolderOrderReference): string {
  return `folder:${referenceKey(reference)}`;
}

function removeItem(state: OrderState, id: string) {
  state.layout = state.layout.filter((member) => member.id !== id);
  state.folders.forEach((folder) => { folder.itemIds = folder.itemIds.filter((itemId) => itemId !== id); });
}

function appendItem(state: OrderState, id: string, folder: SubmittedSaveFolderOrderReference | null) {
  if (folder === null) state.layout.push({ kind: 'item', id });
  else state.folders.find((candidate) => candidate.id === folderKeyFromReference(folder))?.itemIds.push(id);
}

function applyPlacementOperations(state: OrderState, operations: SubmittedSaveOperation[]) {
  operations.forEach((operation) => {
    if (operation.op === 'create_folder') {
      const id = `folder:client:${operation.client_key}`;
      state.layout.push({ kind: 'folder', id });
      state.folders.push({ id, itemIds: [] });
    } else if (operation.op === 'create_item') {
      appendItem(state, `item:client:${operation.client_key}`, operation.folder);
    } else if (operation.op === 'move_item') {
      const id = itemKeyFromReference({ kind: operation.kind, id: operation.id });
      removeItem(state, id);
      appendItem(state, id, operation.to_folder);
    } else if (operation.op === 'delete_item') {
      removeItem(state, itemKeyFromReference({ kind: operation.kind, id: operation.id }));
    } else if (operation.op === 'delete_folder') {
      const id = folderKeyFromReference({ id: operation.id });
      const folder = state.folders.find((candidate) => candidate.id === id);
      state.layout = state.layout.filter((member) => member.id !== id);
      if (folder) state.layout.push(...folder.itemIds.map((itemId) => ({ kind: 'item' as const, id: itemId })));
      state.folders = state.folders.filter((candidate) => candidate.id !== id);
    }
  });
}

function sameMembers(left: Member[], right: Member[]): boolean {
  return left.length === right.length && left.every((member, index) =>
    member.kind === right[index].kind && member.id === right[index].id);
}

export function getSubmittedSaveOrders(
  baseline: SubmittedSaveState,
  current: SubmittedSaveState,
  operations: SubmittedSaveOperation[],
): SubmittedSaveOperation[] {
  const simulated = orderState(baseline);
  const currentOrder = orderState(current);
  applyPlacementOperations(simulated, operations);

  const itemReferences = new Map(current.items.map((item) => [itemKey(item), itemReference(item)]));
  const folderReferences = new Map(current.folders.map((folder) => [folderKey(folder), folderReference(folder)]));
  const orders: SubmittedSaveOperation[] = [];

  for (const folder of current.folders) {
    if (folder.ambiguous) continue;
    const id = folderKey(folder);
    const finalMembers = getContainerMembers(currentOrder, id);
    if (!sameMembers(getContainerMembers(simulated, id), finalMembers)) {
      orders.push({
        op: 'reorder_folder',
        folder: folderReference(folder),
        order: finalMembers.map(({ id: itemId }) => ({ item: itemReferences.get(itemId)! })),
      });
    }
  }

  const finalRoot = getContainerMembers(currentOrder, null);
  if (!sameMembers(getContainerMembers(simulated, null), finalRoot)) {
    const order: SubmittedSaveRootOrderEntry[] = finalRoot.map(({ kind, id }) => kind === 'item'
      ? { item: itemReferences.get(id)! }
      : { folder: folderReferences.get(id)! });
    orders.push({ op: 'reorder_root', order });
  }
  return orders;
}
