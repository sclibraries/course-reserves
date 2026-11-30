import { describe, expect, it } from 'vitest';
import { getLayoutState } from '@/store/reserve/layoutState';
import type { CourseFolder, CourseItem, CourseReserve } from '@/store/reserve/types';
import { addFolder, addItem, deleteFolder, move, moveTo, removeItem } from '@/utils/listLayout';
import type { ListLayoutState } from '@/utils/listLayoutTypes';
import { buildSubmittedSave } from './submittedSavePayload';

const noOperations = { format: 'faculty-save-operations-v1', operations: [] } as const;

function reserve(overrides: Partial<CourseReserve> = {}): CourseReserve {
  return {
    id: 'reserve-1',
    courseCode: 'SYN-100',
    courseTitle: 'Synthetic course',
    section: '01',
    instructors: 'Synthetic instructor',
    term: 'Fall 2026',
    status: 'submitted',
    items: [],
    folders: [],
    layout: [],
    lastUpdated: 'Nov 30, 2026',
    submissionNotes: null,
    neededByDate: null,
    ...overrides,
  };
}

function item(id: string, overrides: Partial<CourseItem> = {}): CourseItem {
  return {
    id,
    title: `Synthetic ${id}`,
    materialType: 'book',
    status: 'pending',
    ...overrides,
  };
}

function folder(id: string, title: string, overrides: Partial<CourseFolder> = {}): CourseFolder {
  return { id, title, itemIds: [], isOpen: false, ...overrides };
}

function emptyLayout(): ListLayoutState {
  return getLayoutState(reserve());
}

function makeLayout({
  folders = [],
  items = [],
  rootOrder,
}: {
  folders?: CourseFolder[];
  items?: CourseItem[];
  rootOrder?: string[];
} = {}): ListLayoutState {
  let state = emptyLayout();
  [...folders].reverse().forEach((entry) => { state = addFolder(state, entry); });
  items.forEach((entry) => { state = addItem(state, entry, entry.folderId); });
  rootOrder?.forEach((id) => { state = moveTo(state, id, { end: true }); });
  return state;
}

function saveState(
  layout: ListLayoutState,
  headers: Partial<Pick<CourseReserve, 'courseTitle' | 'submissionNotes' | 'neededByDate'>> = {},
) {
  const loaded = getLayoutState(reserve({ ...layout, ...headers }));
  return {
    courseTitle: headers.courseTitle ?? 'Synthetic course',
    submissionNotes: headers.submissionNotes ?? null,
    neededByDate: headers.neededByDate ?? null,
    items: loaded.items,
    folders: loaded.folders,
    layout: loaded.layout,
  };
}

function emptyCreateData(title: string, material_type: string, faculty_notes: string | null = null) {
  return {
    title,
    material_type,
    authors: null,
    publisher: null,
    publicationYear: null,
    isbn: null,
    issn: null,
    doi: null,
    edition: null,
    oclcNumber: null,
    journalTitle: null,
    volume: null,
    issue: null,
    pages: null,
    url: null,
    displayStartDate: null,
    displayEndDate: null,
    assignedPages: null,
    faculty_notes,
    is_reuse: false,
    priority: 'medium',
    barcode: null,
    call_number: null,
    source_resource_id: null,
    source_folio_instance_id: null,
    instance_id: null,
    instance_hrid: null,
    holdings_id: null,
    chapter_title: null,
    copy: null,
    temporary_location_id: null,
    permanent_location_id: null,
    eds: null,
    temporary_location: null,
    permanent_location: null,
  };
}

describe('buildSubmittedSave', () => {
  it('omits untouched state, reverted edits, and create-delete reversals', () => {
    const originalFolder = folder('folder-10', 'Week 1', { backendFolderId: '10' });
    const original = item('material-new-21', {
      backendItemId: '21', backendKind: 'new', folderId: originalFolder.id,
    });
    const baselineLayout = makeLayout({
      folders: [originalFolder], items: [original], rootOrder: [originalFolder.id],
    });
    const baseline = saveState(baselineLayout);
    const remappedFolder = folder('folder-reloaded', 'Week 1', { backendFolderId: '10' });
    const remappedItem = item('item-reloaded', {
      backendItemId: '21', backendKind: 'new', folderId: remappedFolder.id, title: original.title,
    });
    expect(buildSubmittedSave(baseline, saveState(makeLayout({
      folders: [remappedFolder], items: [remappedItem], rootOrder: [remappedFolder.id],
    })))).toEqual(noOperations);

    const changed = { ...original, title: 'Temporary title' };
    const reverted = { ...changed, title: original.title };
    const revertedLayout = { ...baselineLayout, items: [reverted] };
    expect(buildSubmittedSave(baseline, saveState(revertedLayout))).toEqual(noOperations);

    const addedThenRemoved = removeItem(
      addItem(baselineLayout, item('local-item')),
      'local-item',
    );
    expect(buildSubmittedSave(baseline, saveState(addedThenRemoved))).toEqual(noOperations);

    const folderAddedThenDeleted = deleteFolder(
      addFolder(baselineLayout, folder('local-folder', 'Week 2')),
      'local-folder',
    );
    expect(buildSubmittedSave(baseline, saveState(folderAddedThenDeleted))).toEqual(noOperations);
  });

  it('rejects unknown server item and folder identities instead of creating them', () => {
    const baseline = saveState(emptyLayout());
    const unknownItem = item('material-new-99', { backendItemId: '99', backendKind: 'new' });
    const itemState = saveState(addItem(emptyLayout(), unknownItem));
    expect(() => buildSubmittedSave(baseline, itemState)).toThrow(/unknown.*item.*identity/i);

    const unknownFolder = folder('folder-99', 'Unknown', { backendFolderId: '99' });
    const folderState = saveState(addFolder(emptyLayout(), unknownFolder));
    expect(() => buildSubmittedSave(baseline, folderState)).toThrow(/unknown.*folder.*identity/i);
  });

  it('emits creates without orders when appending alone gives the final root and folder orders', () => {
    const target = folder('folder-10', 'Week 1', { backendFolderId: '10' });
    const existingChild = item('material-new-21', {
      backendItemId: '21', backendKind: 'new', folderId: target.id,
    });
    const existingRoot = item('material-new-22', { backendItemId: '22', backendKind: 'new' });
    const baselineLayout = makeLayout({
      folders: [target],
      items: [existingChild, existingRoot],
      rootOrder: [target.id, existingRoot.id],
    });
    const addedRoot = item('local-root-item', { title: 'New root reading' });
    const addedChild = item('local-folder-item', { title: 'New folder reading' });
    let currentLayout = addItem(baselineLayout, addedRoot);
    currentLayout = addItem(currentLayout, addedChild, target.id);
    const baseline = saveState(baselineLayout);
    const current = saveState(currentLayout);

    expect(buildSubmittedSave(baseline, current)).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [
        {
          op: 'create_item',
          client_key: 'local-root-item',
          folder: null,
          data: emptyCreateData('New root reading', 'book'),
        },
        {
          op: 'create_item',
          client_key: 'local-folder-item',
          folder: { id: 10 },
          data: emptyCreateData('New folder reading', 'book'),
        },
      ],
    });
  });

  it('orders every final root member after an insertion', () => {
    const first = item('material-new-21', { backendItemId: '21', backendKind: 'new' });
    const second = item('material-new-22', { backendItemId: '22', backendKind: 'new' });
    const baselineLayout = makeLayout({ items: [first, second], rootOrder: [first.id, second.id] });
    const added = item('local-item-1', { title: 'Inserted reading' });
    const withAdded = addItem(baselineLayout, added);
    const current = saveState(moveTo(withAdded, added.id, { before: first.id }));

    expect(buildSubmittedSave(saveState(baselineLayout), current)).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [
        {
          op: 'create_item',
          client_key: 'local-item-1',
          folder: null,
          data: emptyCreateData('Inserted reading', 'book'),
        },
        {
          op: 'reorder_root',
          order: [
            { item: { client_key: 'local-item-1' } },
            { item: { kind: 'new', id: 21 } },
            { item: { kind: 'new', id: 22 } },
          ],
        },
      ],
    });
  });

  it('emits a move and a complete folder order when the move appends in the wrong place', () => {
    const first = item('material-new-21', { backendItemId: '21', backendKind: 'new', folderId: 'folder-10' });
    const second = item('material-new-22', { backendItemId: '22', backendKind: 'new', folderId: 'folder-10' });
    const moved = item('material-new-23', { backendItemId: '23', backendKind: 'new' });
    const target = folder('folder-10', 'Week 1', { backendFolderId: '10' });
    const baselineLayout = makeLayout({
      folders: [target],
      items: [first, second, moved],
      rootOrder: [target.id, moved.id],
    });
    const current = saveState(moveTo(baselineLayout, moved.id, { intoFolder: target.id, index: 1 }));

    expect(buildSubmittedSave(saveState(baselineLayout), current)).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [
        { op: 'move_item', kind: 'new', id: 23, to_folder: { id: 10 } },
        {
          op: 'reorder_folder',
          folder: { id: 10 },
          order: [
            { item: { kind: 'new', id: 21 } },
            { item: { kind: 'new', id: 23 } },
            { item: { kind: 'new', id: 22 } },
          ],
        },
      ],
    });
  });

  it('emits the full create, change, move, delete, folder and order envelope', () => {
    const weekOne = folder('folder-10', 'Week 1', { backendFolderId: '10' });
    const weekTwo = folder('folder-11', 'Week 2', { backendFolderId: '11' });
    const dropped = folder('folder-12', 'Drop', { backendFolderId: '12' });
    const edited = item('material-new-21', {
      backendItemId: '21', backendKind: 'new', folderId: weekOne.id, notes: 'Old note',
    });
    const moved = item('material-new-22', { backendItemId: '22', backendKind: 'new' });
    const released = item('material-new-23', { backendItemId: '23', backendKind: 'new', folderId: dropped.id });
    const deleted = item('material-new-25', { backendItemId: '25', backendKind: 'new' });
    const baselineLayout = makeLayout({
      folders: [weekOne, weekTwo, dropped],
      items: [edited, moved, released, deleted],
      rootOrder: [weekOne.id, moved.id, weekTwo.id, dropped.id, deleted.id],
    });
    const baseline = saveState(baselineLayout);

    const createdFolder = folder('folder-local-1', 'Week 3');
    const createdItem = item('local-item-1', {
      title: 'Initial title', materialType: 'article', notes: 'New note', isReuse: false,
    });
    let currentLayout = addFolder(baselineLayout, createdFolder);
    currentLayout = addItem(currentLayout, createdItem, createdFolder.id);
    currentLayout = {
      ...currentLayout,
      items: currentLayout.items.map((candidate) => candidate.id === createdItem.id
        ? { ...candidate, title: 'Final title' }
        : candidate.id === edited.id
          ? { ...candidate, notes: 'Updated note' }
          : candidate),
    };
    currentLayout = moveTo(currentLayout, moved.id, { intoFolder: weekTwo.id, index: 0 });
    currentLayout = removeItem(currentLayout, deleted.id);
    currentLayout = {
      ...currentLayout,
      folders: currentLayout.folders.map((candidate) => candidate.id === weekTwo.id
        ? { ...candidate, title: 'Week 2 revised' }
        : candidate),
    };
    currentLayout = deleteFolder(currentLayout, dropped.id);
    const current = saveState(currentLayout, { submissionNotes: 'Updated request note' });
    const before = structuredClone({ baseline, current });
    const expected = {
      format: 'faculty-save-operations-v1',
      submission: { submission_notes: 'Updated request note' },
      operations: [
        { op: 'create_folder', client_key: 'folder-local-1', name: 'Week 3' },
        {
          op: 'create_item',
          client_key: 'local-item-1',
          folder: { client_key: 'folder-local-1' },
          data: emptyCreateData('Final title', 'article', 'New note'),
        },
        { op: 'change_item', kind: 'new', id: 21, changes: { faculty_notes: 'Updated note' } },
        { op: 'move_item', kind: 'new', id: 22, to_folder: { id: 11 } },
        { op: 'delete_item', kind: 'new', id: 25 },
        { op: 'rename_folder', id: 11, name: 'Week 2 revised' },
        { op: 'delete_folder', id: 12 },
        {
          op: 'reorder_root',
          order: [
            { folder: { client_key: 'folder-local-1' } },
            { folder: { id: 10 } },
            { folder: { id: 11 } },
            { item: { kind: 'new', id: 23 } },
          ],
        },
      ],
    };

    expect(buildSubmittedSave(baseline, current)).toEqual(expected);
    expect(buildSubmittedSave(baseline, current)).toEqual(expected);
    expect({ baseline, current }).toEqual(before);
  });

  it('includes legacy and orphan root items, includes ambiguous root folders, and omits their child order', () => {
    const ambiguous = folder('folder-10', 'Shared name', { backendFolderId: '10', ambiguous: true });
    const childOne = item('material-new-21', { backendItemId: '21', backendKind: 'new', folderId: ambiguous.id });
    const childTwo = item('material-new-22', { backendItemId: '22', backendKind: 'new', folderId: ambiguous.id });
    const legacy = item('material-reuse-23', {
      backendItemId: '23', backendKind: 'reuse', isReuse: true, notes: 'Original legacy note',
    });
    const orphan = item('material-new-24', {
      backendItemId: '24', backendKind: 'new', folderId: 'orphan-folder', title: 'Orphan-named root item',
    });
    const last = item('material-new-25', { backendItemId: '25', backendKind: 'new' });
    const baselineLayout = makeLayout({
      folders: [ambiguous],
      items: [childOne, childTwo, legacy, orphan, last],
      rootOrder: [ambiguous.id, legacy.id, orphan.id, last.id],
    });
    let currentLayout = move(baselineLayout, childTwo.id, 'up');
    currentLayout = moveTo(currentLayout, last.id, { before: legacy.id });
    currentLayout = {
      ...currentLayout,
      items: currentLayout.items.map((candidate) => candidate.id === legacy.id
        ? { ...candidate, notes: 'Ignored legacy edit' }
        : candidate),
    };

    expect(buildSubmittedSave(saveState(baselineLayout), saveState(currentLayout))).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [{
        op: 'reorder_root',
        order: [
          { folder: { id: 10 } },
          { item: { kind: 'new', id: 25 } },
          { item: { kind: 'reuse', id: 23 } },
          { item: { kind: 'new', id: 24 } },
        ],
      }],
    });
  });
});
