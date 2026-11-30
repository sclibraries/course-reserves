import { createSubmittedItemData, getSubmittedHeaderChanges, getSubmittedItemChanges } from './submittedSaveFields';
import type { SubmittedSaveOperation, SubmittedSavePayload } from './submittedSaveTypes';
import {
  folderIdentity,
  folderKey,
  folderReference,
  getSubmittedSaveOrders,
  itemIdentity,
  itemReference,
  type SubmittedSaveFolder,
  type SubmittedSaveItem,
  type SubmittedSaveState,
} from './submittedSaveOrder';

function containingFolder(state: SubmittedSaveState, item: SubmittedSaveItem): SubmittedSaveFolder | undefined {
  return state.folders.find((folder) => folder.itemIds.includes(item.id));
}

function itemServerReference(item: SubmittedSaveItem) {
  const reference = itemReference(item);
  if ('client_key' in reference) throw new Error(`Expected a submitted item identity: ${item.id}`);
  return reference;
}

function folderServerReference(folder: SubmittedSaveFolder) {
  const reference = folderReference(folder);
  if ('client_key' in reference) throw new Error(`Expected a submitted folder identity: ${folder.id}`);
  return reference;
}

function assertKnownCurrentIdentities(
  baselineItems: Map<string, SubmittedSaveItem>,
  baselineFolders: Map<string, SubmittedSaveFolder>,
  current: SubmittedSaveState,
) {
  current.items.forEach((item) => {
    const identity = itemIdentity(item);
    if (identity && !baselineItems.has(identity)) throw new Error(`Unknown submitted item identity: ${identity}`);
  });
  current.folders.forEach((folder) => {
    const identity = folderIdentity(folder);
    if (identity && !baselineFolders.has(identity)) throw new Error(`Unknown submitted folder identity: ${identity}`);
  });
}

export function buildSubmittedSave(baseline: SubmittedSaveState, current: SubmittedSaveState): SubmittedSavePayload {
  const baselineItems = new Map<string, SubmittedSaveItem>();
  const baselineFolders = new Map<string, SubmittedSaveFolder>();
  baseline.items.forEach((item) => {
    const identity = itemIdentity(item);
    if (identity) baselineItems.set(identity, item);
  });
  baseline.folders.forEach((folder) => {
    const identity = folderIdentity(folder);
    if (identity) baselineFolders.set(identity, folder);
  });
  assertKnownCurrentIdentities(baselineItems, baselineFolders, current);

  const currentItems = new Map<string, SubmittedSaveItem>();
  const currentFolders = new Map<string, SubmittedSaveFolder>();
  current.items.forEach((item) => {
    const identity = itemIdentity(item);
    if (identity) currentItems.set(identity, item);
  });
  current.folders.forEach((folder) => {
    const identity = folderIdentity(folder);
    if (identity) currentFolders.set(identity, folder);
  });

  const folderCreates: SubmittedSaveOperation[] = current.folders
    .filter((folder) => folderIdentity(folder) === null)
    .map((folder) => ({ op: 'create_folder', client_key: folder.id, name: folder.title }));
  const itemCreates: SubmittedSaveOperation[] = current.items
    .filter((item) => itemIdentity(item) === null)
    .map((item) => {
      const folder = containingFolder(current, item);
      return {
        op: 'create_item',
        client_key: item.id,
        folder: folder ? folderReference(folder) : null,
        data: createSubmittedItemData(item),
      };
    });

  const changes: SubmittedSaveOperation[] = [];
  const moves: SubmittedSaveOperation[] = [];
  current.items.forEach((item) => {
    const identity = itemIdentity(item);
    if (!identity) return;
    const previous = baselineItems.get(identity)!;
    const reference = itemServerReference(item);
    if (item.backendKind !== 'reuse') {
      const itemChanges = getSubmittedItemChanges(previous, item);
      if (Object.keys(itemChanges).length) {
        changes.push({ op: 'change_item', kind: reference.kind, id: reference.id, changes: itemChanges });
      }
    }

    const previousFolder = containingFolder(baseline, previous);
    const currentFolder = containingFolder(current, item);
    const previousFolderIdentity = previousFolder ? folderIdentity(previousFolder) : null;
    const previousFolderKey = previousFolder ? folderKey(previousFolder) : null;
    const currentFolderKey = currentFolder ? folderKey(currentFolder) : null;
    if (previousFolderKey === currentFolderKey) return;

    const oldFolderWasDeleted = previousFolderIdentity !== null && !currentFolders.has(previousFolderIdentity);
    if (oldFolderWasDeleted && !currentFolder) return;

    moves.push({
      op: 'move_item',
      kind: reference.kind,
      id: reference.id,
      to_folder: currentFolder ? folderReference(currentFolder) : null,
    });
  });

  const itemDeletes: SubmittedSaveOperation[] = [];
  baseline.items.forEach((item) => {
    const identity = itemIdentity(item);
    if (!identity || currentItems.has(identity)) return;
    const reference = itemServerReference(item);
    itemDeletes.push({ op: 'delete_item', kind: reference.kind, id: reference.id });
  });

  const folderRenames: SubmittedSaveOperation[] = [];
  current.folders.forEach((folder) => {
    const identity = folderIdentity(folder);
    if (!identity) return;
    const previous = baselineFolders.get(identity)!;
    if (previous.title !== folder.title) {
      folderRenames.push({ op: 'rename_folder', id: folderServerReference(folder).id, name: folder.title });
    }
  });

  const folderDeletes: SubmittedSaveOperation[] = [];
  baseline.folders.forEach((folder) => {
    const identity = folderIdentity(folder);
    if (!identity || currentFolders.has(identity)) return;
    folderDeletes.push({ op: 'delete_folder', id: folderServerReference(folder).id });
  });

  const operations: SubmittedSaveOperation[] = [
    ...folderCreates,
    ...itemCreates,
    ...changes,
    ...moves,
    ...itemDeletes,
    ...folderRenames,
    ...folderDeletes,
  ];
  operations.push(...getSubmittedSaveOrders(baseline, current, operations));

  const submission = getSubmittedHeaderChanges(baseline, current);
  return {
    format: 'faculty-save-operations-v1',
    ...(Object.keys(submission).length ? { submission } : {}),
    operations,
  };
}
