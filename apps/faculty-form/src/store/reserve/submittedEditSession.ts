import {
  getSubmittedHeaderChanges,
  getSubmittedItemChanges,
  SUBMITTED_EDITABLE_ITEM_FIELDS,
} from '@/handlers/submittedSaveFields';
import type { SubmittedSaveState } from '@/handlers/submittedSaveOrder';
import type { CourseItem, CourseReserve, SubmittedBaseline, SubmittedBaselineFolder, SubmittedBaselineItem } from './types';

export type SubmittedEditStatus =
  | { kind: 'draft' }
  | { kind: 'untracked' }
  | { kind: 'tracked'; isDirty: boolean };

export interface SubmittedRefetchResult {
  reserve: CourseReserve;
  hasRemoteDataChanged: boolean | null;
}

type CapturedContent = Pick<SubmittedBaseline, 'submissionUuid' | 'courseTitle' | 'submissionNotes' | 'neededByDate'> & {
  items: readonly SubmittedBaselineItem[];
  folders: readonly SubmittedBaselineFolder[];
  layout: SubmittedBaseline['layout'];
};

function itemIdentity(item: Pick<CourseItem, 'id' | 'backendItemId' | 'backendKind'>): string {
  return item.backendItemId
    ? `server-item:${item.backendKind || ''}:${item.backendItemId}`
    : `browser-item:${item.id}`;
}

function folderIdentity(folder: Pick<SubmittedBaselineFolder, 'id' | 'backendFolderId'>): string {
  return folder.backendFolderId
    ? `server-folder:${folder.backendFolderId}`
    : `browser-folder:${folder.id}`;
}

function editableItemValues(item: CourseItem): Pick<SubmittedBaselineItem, keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS> {
  return Object.fromEntries(Object.keys(SUBMITTED_EDITABLE_ITEM_FIELDS)
    .filter((field) => item[field as keyof CourseItem] !== undefined)
    .map((field) => [field, item[field as keyof CourseItem]])) as Pick<
      SubmittedBaselineItem,
      keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS
    >;
}

function captureContent(reserve: CourseReserve): CapturedContent {
  const folderIdentities = new Map(reserve.folders.map((folder) => [folder.id, folderIdentity(folder)]));
  const itemIdentities = new Map(reserve.items.map((item) => [item.id, itemIdentity(item)]));
  const items = reserve.items.map((item) => ({
    identity: itemIdentity(item),
    id: item.id,
    ...(item.backendItemId ? { backendItemId: item.backendItemId } : {}),
    ...(item.backendKind ? { backendKind: item.backendKind } : {}),
    ...editableItemValues(item),
    container: item.folderId
      ? folderIdentities.get(item.folderId) ?? `browser-folder:${item.folderId}`
      : null,
  }));
  const folders = reserve.folders.map((folder) => ({
    identity: folderIdentity(folder),
    id: folder.id,
    ...(folder.backendFolderId ? { backendFolderId: folder.backendFolderId } : {}),
    title: folder.title,
    itemIds: folder.itemIds.map((id) => itemIdentities.get(id) ?? `browser-item:${id}`),
  }));

  return {
    submissionUuid: reserve.submissionUuid ?? reserve.id,
    courseTitle: reserve.courseTitle,
    ...(reserve.submissionNotes !== undefined ? { submissionNotes: reserve.submissionNotes } : {}),
    ...(reserve.neededByDate !== undefined ? { neededByDate: reserve.neededByDate } : {}),
    items,
    folders,
    layout: reserve.layout.map(({ kind, id }) => ({
      kind,
      id: kind === 'folder'
        ? folderIdentities.get(id) ?? `browser-folder:${id}`
        : itemIdentities.get(id) ?? `browser-item:${id}`,
    })),
  };
}

function makeSubmittedBaseline(serverReserve: CourseReserve): SubmittedBaseline {
  if (!serverReserve.submissionUuid) {
    throw new Error('A submitted baseline requires a server submission identity');
  }

  return { version: 1, ...captureContent(serverReserve) };
}

function contentDiffers(baseline: SubmittedBaseline, current: CapturedContent): boolean {
  if (baseline.submissionUuid !== current.submissionUuid) return true;
  if (Object.keys(getSubmittedHeaderChanges(baseline, current)).length > 0) return true;

  const baselineItems = new Map(baseline.items.map((item) => [item.identity, item]));
  if (baselineItems.size !== current.items.length) return true;
  for (const item of current.items) {
    const previous = baselineItems.get(item.identity);
    if (!previous || previous.container !== item.container) return true;
    // Status satisfies CourseItem's shape; B1's comparator ignores it.
    if (Object.keys(getSubmittedItemChanges(
      { ...previous, status: 'draft' },
      { ...item, status: 'draft' },
    )).length > 0) return true;
  }

  const baselineFolders = new Map(baseline.folders.map((folder) => [folder.identity, folder]));
  if (baselineFolders.size !== current.folders.length) return true;
  for (const folder of current.folders) {
    const previous = baselineFolders.get(folder.identity);
    if (!previous || previous.title !== folder.title || !sameValues(previous.itemIds, folder.itemIds)) return true;
  }

  return !sameLayout(baseline.layout, current.layout);
}

function sameValues(left: readonly string[], right: readonly string[]): boolean {
  return left.length === right.length && left.every((value, index) => value === right[index]);
}

function sameLayout(left: SubmittedBaseline['layout'], right: SubmittedBaseline['layout']): boolean {
  return left.length === right.length && left.every((entry, index) => (
    entry.kind === right[index].kind && entry.id === right[index].id
  ));
}

export function adoptSubmittedServerReserve(serverReserve: CourseReserve): CourseReserve {
  return { ...serverReserve, submittedBaseline: makeSubmittedBaseline(serverReserve) };
}

export function getSubmittedSaveStates(reserve: CourseReserve): {
  baseline: SubmittedSaveState;
  current: SubmittedSaveState;
} {
  const baseline = reserve.submittedBaseline;
  if (!baseline) throw new Error('Submitted save state requires a tracked reserve');

  return {
    baseline: {
      courseTitle: baseline.courseTitle,
      submissionNotes: baseline.submissionNotes ?? null,
      neededByDate: baseline.neededByDate ?? null,
      items: baseline.items.map((item) => ({ ...item, id: item.identity, status: 'draft' })),
      folders: baseline.folders.map((folder) => ({ ...folder, id: folder.identity, itemIds: [...folder.itemIds] })),
      layout: baseline.layout.map(({ kind, id }) => ({ kind, id })),
    },
    current: {
      courseTitle: reserve.courseTitle,
      submissionNotes: reserve.submissionNotes ?? null,
      neededByDate: reserve.neededByDate ?? null,
      items: reserve.items,
      folders: reserve.folders,
      layout: reserve.layout,
    },
  };
}

export function getSubmittedEditStatus(reserve: CourseReserve): SubmittedEditStatus {
  if (reserve.status === 'draft') return { kind: 'draft' };
  if (reserve.submittedBaseline === undefined) return { kind: 'untracked' };
  return {
    kind: 'tracked',
    isDirty: contentDiffers(reserve.submittedBaseline, captureContent(reserve)),
  };
}

export function hasUnsavedSubmittedEdits(
  reserve: CourseReserve,
  status = getSubmittedEditStatus(reserve),
): boolean {
  return status.kind === 'tracked' && status.isDirty;
}

function mergeAuthorityMetadata(local: CourseReserve, server: CourseReserve): CourseReserve {
  const serverItems = new Map(server.items
    .filter((item) => item.backendItemId && item.backendKind)
    .map((item) => [`${item.backendKind}:${item.backendItemId}`, item]));
  const serverFolders = new Map(server.folders
    .filter((folder) => folder.backendFolderId)
    .map((folder) => [folder.backendFolderId!, folder]));

  return {
    ...local,
    status: server.status,
    lastUpdated: server.lastUpdated,
    assigneeStaffUserId: server.assigneeStaffUserId,
    isLocked: server.isLocked,
    lockedAt: server.lockedAt,
    lockedBy: server.lockedBy,
    lockReason: server.lockReason,
    canEdit: server.canEdit,
    access: server.access,
    proxyCanEdit: server.proxyCanEdit,
    items: local.items.map((item) => {
      if (!item.backendItemId || !item.backendKind) return item;
      const authority = serverItems.get(`${item.backendKind}:${item.backendItemId}`);
      return authority ? {
        ...item,
        status: authority.status,
        lock: authority.lock,
        capabilities: authority.capabilities,
      } : item;
    }),
    folders: local.folders.map((folder) => {
      if (!folder.backendFolderId) return folder;
      const authority = serverFolders.get(folder.backendFolderId);
      return authority ? { ...folder, ambiguous: authority.ambiguous } : folder;
    }),
  };
}

export function refreshSubmittedReserve(
  local: CourseReserve | undefined,
  serverReserve: CourseReserve,
): SubmittedRefetchResult {
  if (!local) return { reserve: adoptSubmittedServerReserve(serverReserve), hasRemoteDataChanged: false };

  const editStatus = getSubmittedEditStatus(local);
  if (editStatus.kind !== 'tracked') {
    return { reserve: adoptSubmittedServerReserve(serverReserve), hasRemoteDataChanged: null };
  }
  if (!editStatus.isDirty) {
    return { reserve: adoptSubmittedServerReserve(serverReserve), hasRemoteDataChanged: false };
  }

  return {
    reserve: mergeAuthorityMetadata(local, serverReserve),
    hasRemoteDataChanged: contentDiffers(local.submittedBaseline!, captureContent(serverReserve)),
  };
}
