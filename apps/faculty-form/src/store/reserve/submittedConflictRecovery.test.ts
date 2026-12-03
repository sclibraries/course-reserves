import { describe, expect, it } from 'vitest';
import { buildSubmittedSave } from '@/handlers/submittedSavePayload';
import type { SubmittedSaveConflict } from '@/handlers/submittedSaveTypes';
import { getSubmittedSaveStates, adoptSubmittedServerReserve } from './submittedEditSession';
import { recoverSubmittedConflict } from './submittedConflictRecovery';
import type { CourseFolder, CourseItem, CourseReserve, ListLayoutEntry } from './types';

describe('recoverSubmittedConflict', () => {
  it('restores locked edits and folder deletion while keeping unrelated intent', () => {
    const server = trackedServer(
      [item(11, 'Locked item'), item(12, 'Other item'), item(13, 'Deleted-folder member', 'folder-7'),
        item(14, 'Renamed-folder member', 'folder-8')],
      [folder(7, 'Week 1', ['item-13']), folder(8, 'Week 2', ['item-14'])],
      [entry('item', 'item-11'), entry('item', 'item-12'), entry('folder', 'folder-7'), entry('folder', 'folder-8')],
    );
    const local: CourseReserve = {
      ...server,
      courseTitle: 'Local course title',
      items: [
        { ...server.items[0], title: 'Local locked edit' },
        { ...server.items[1], title: 'Local surviving edit' },
        { ...server.items[2], folderId: undefined },
        server.items[3],
        item('local-reading', 'New reading', 'folder-8'),
      ],
      folders: [
        { ...server.folders[1], title: 'Local Week 2', itemIds: ['item-14', 'local-reading'] },
      ],
      layout: [entry('item', 'item-12'), entry('item', 'item-11'), entry('folder', 'folder-8'),
        entry('item', 'item-13')],
    };
    const conflict: SubmittedSaveConflict = {
      error_code: 'item_locked',
      message: 'Conflict',
      reference: 'synthetic-ref',
      conflicts: [{ kind: 'new', id: 11, title: 'Locked item', reason: 'edit', lock: 'in_progress' }],
      folder_conflicts: [
        {
          folder_id: 7,
          name: 'Week 1',
          reason: 'folder_delete',
          items: [{ kind: 'new', id: 13, title: 'Deleted-folder member', lock: 'review' }],
        },
        {
          folder_id: 8,
          name: 'Week 2',
          reason: 'folder_rename',
          items: [{ kind: 'new', id: 14, title: 'Renamed-folder member', lock: 'review' }],
        },
      ],
    };

    const result = recoverSubmittedConflict(local, server, conflict);

    expect(result.kind).toBe('recovered');
    if (result.kind !== 'recovered') return;
    expect(result.reserve.items.map(({ id, title, folderId }) => ({ id, title, folderId }))).toEqual([
      { id: 'item-11', title: 'Locked item', folderId: undefined },
      { id: 'item-12', title: 'Local surviving edit', folderId: undefined },
      { id: 'item-13', title: 'Deleted-folder member', folderId: 'folder-7' },
      { id: 'item-14', title: 'Renamed-folder member', folderId: 'folder-8' },
      { id: 'local-reading', title: 'New reading', folderId: 'folder-8' },
    ]);
    expect(result.reserve.courseTitle).toBe('Local course title');
    expect(result.reserve.layout).toEqual(server.layout);
    expect(result.reorder).toEqual(['root']);
    expect(result.reserve.folders.map(({ id, title, itemIds }) => ({ id, title, itemIds }))).toEqual([
      { id: 'folder-7', title: 'Week 1', itemIds: ['item-13'] },
      { id: 'folder-8', title: 'Week 2', itemIds: ['item-14', 'local-reading'] },
    ]);
    expect(result.restored).toEqual([
      { kind: 'item', title: 'Locked item', removed: false },
      { kind: 'folder', title: 'Week 1', removed: false },
      { kind: 'item', title: 'Deleted-folder member', removed: false },
      { kind: 'folder', title: 'Week 2', removed: false },
      { kind: 'item', title: 'Renamed-folder member', removed: false },
    ]);
    expect(nextPayload(result.reserve)).toMatchObject({
      submission: { course_title: 'Local course title' },
      operations: [
        { op: 'create_item', client_key: 'local-reading', folder: { id: 8 } },
        { op: 'change_item', kind: 'new', id: 12, changes: { title: 'Local surviving edit' } },
      ],
    });
  });

  it('drops attempted orders after order_stale and appends surviving creates and moves', () => {
    const server = trackedServer(
      [item(11, 'First'), item(12, 'Moved'), item(13, 'Folder first', 'folder-7'), item(14, 'Folder second', 'folder-7')],
      [folder(7, 'Week 1', ['item-13', 'item-14'])],
      [entry('item', 'item-11'), entry('folder', 'folder-7'), entry('item', 'item-12')],
    );
    const local: CourseReserve = {
      ...server,
      items: [
        server.items[0],
        { ...server.items[1], folderId: 'folder-7' },
        server.items[2],
        server.items[3],
        item('local-reading', 'New reading'),
      ],
      folders: [{ ...server.folders[0], itemIds: ['item-12', 'item-13', 'item-14'] }],
      layout: [entry('item', 'local-reading'), entry('item', 'item-11'), entry('folder', 'folder-7')],
    };
    const conflict: SubmittedSaveConflict = {
      error_code: 'order_stale',
      message: 'Order changed',
      reference: 'synthetic-ref',
    };

    const result = recoverSubmittedConflict(local, server, conflict);

    expect(result.kind).toBe('recovered');
    if (result.kind !== 'recovered') return;
    expect(result.reserve.layout).toEqual([
      entry('item', 'item-11'), entry('folder', 'folder-7'), entry('item', 'local-reading'),
    ]);
    expect(result.reserve.folders[0].itemIds).toEqual(['item-13', 'item-14', 'item-12']);
    expect(result.reorder).toEqual(['Week 1', 'root']);
    expect(nextPayload(result.reserve).operations.map((operation) => operation.op)).toEqual([
      'create_item', 'move_item',
    ]);
  });

  it('drops an edit for an existing item missing from the server instead of creating it', () => {
    const localServer = trackedServer([item(11, 'Original')], [], [entry('item', 'item-11')]);
    const local: CourseReserve = {
      ...localServer,
      items: [{ ...localServer.items[0], title: 'Local edit' }],
    };
    const server = trackedServer([], [], []);
    const conflict: SubmittedSaveConflict = {
      error_code: 'item_locked',
      message: 'Conflict',
      reference: 'synthetic-ref',
      conflicts: [{ kind: 'new', id: 11, title: 'Server item title', reason: 'edit', lock: 'finished' }],
      folder_conflicts: [],
    };

    const result = recoverSubmittedConflict(local, server, conflict);

    expect(result.kind).toBe('recovered');
    if (result.kind !== 'recovered') return;
    expect(nextPayload(result.reserve).operations).toEqual([]);
    expect(result.reserve.items).toEqual([]);
    expect(result.restored).toEqual([{ kind: 'item', title: 'Server item title', removed: true }]);
  });

  it('keeps local work when a conflict identity is absent from the baseline and server', () => {
    const server = trackedServer([item(11, 'Known')], [], [entry('item', 'item-11')]);
    const local: CourseReserve = { ...server, courseTitle: 'Local title' };
    const conflict: SubmittedSaveConflict = {
      error_code: 'item_locked',
      message: 'Conflict',
      reference: 'synthetic-ref',
      conflicts: [{ kind: 'new', id: 99, title: 'Unknown item', reason: 'edit', lock: 'review' }],
      folder_conflicts: [],
    };

    expect(recoverSubmittedConflict(local, server, conflict)).toEqual({ kind: 'unresolved' });
    expect(local.courseTitle).toBe('Local title');
  });
});

function nextPayload(reserve: CourseReserve) {
  const states = getSubmittedSaveStates(reserve);
  return buildSubmittedSave(states.baseline, states.current);
}

function trackedServer(items: CourseItem[], folders: CourseFolder[], layout: ListLayoutEntry[]): CourseReserve {
  return adoptSubmittedServerReserve({
    id: 'submission-1',
    submissionUuid: 'submission-1',
    courseCode: 'SYN-100',
    courseTitle: 'Synthetic course',
    section: '01',
    instructors: 'Synthetic instructor',
    term: 'Fall 2026',
    status: 'submitted',
    items,
    folders,
    layout,
    lastUpdated: 'Dec 1, 2026',
    submissionNotes: null,
    neededByDate: null,
  });
}

function item(id: string | number, title: string, folderId?: string): CourseItem {
  const itemId = typeof id === 'number' ? `item-${id}` : id;
  const serverId = typeof id === 'number' ? String(id) : undefined;
  return {
    id: itemId,
    ...(serverId ? { backendItemId: serverId, backendKind: 'new' as const } : {}),
    title,
    materialType: 'book',
    status: 'draft',
    ...(folderId ? { folderId } : {}),
  };
}

function folder(id: number, title: string, itemIds: string[]): CourseFolder {
  return { id: `folder-${id}`, backendFolderId: String(id), title, itemIds, isOpen: false };
}

function entry(kind: ListLayoutEntry['kind'], id: string): ListLayoutEntry {
  return { kind, id };
}
