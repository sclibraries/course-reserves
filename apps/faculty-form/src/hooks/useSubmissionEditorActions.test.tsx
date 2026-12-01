import React, { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ItemData } from '@/components/ItemModal';
import type { CourseFolder, CourseItem } from '@/store/courseReservesStore';
import { useReserveStore } from '@/store/useReserveStore';
import { notify } from '@/services/notify';
import { useSubmissionEditorActions } from './useSubmissionEditorActions';

vi.mock('@/services/notify', () => ({ notify: { error: vi.fn(), success: vi.fn(), info: vi.fn() } }));

vi.hoisted(() => {
  const values: Record<string, string> = {};
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
    key: (index: number) => Object.keys(values)[index] ?? null,
    get length() { return Object.keys(values).length; },
  });
});

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const editingItem: ItemData & { id: string } = {
  id: 'server-item', materialType: 'Book', title: 'Original title', author: '', citation: '', sourceLink: '',
  requestType: '', publicNote: '',
};

const itemData: ItemData = {
  materialType: 'Book', title: 'Changed title', author: '', citation: '', sourceLink: '',
  requestType: '', publicNote: '',
};

function addReserve(items: CourseItem[], folders: CourseFolder[] = []): string {
  return useReserveStore.getState().addReserve({
    courseCode: 'BIO 220', courseTitle: 'Synthetic Ecology', section: '01', instructors: 'Test Faculty',
    term: 'Fall 2026', status: 'submitted', items, folders, canEdit: true,
    layout: [
      ...folders.map((folder) => ({ kind: 'folder' as const, id: folder.id })),
      ...items.filter((item) => !item.folderId).map((item) => ({ kind: 'item' as const, id: item.id })),
    ],
  });
}

function mountActions(
  reserveId: string,
  initialItem?: ItemData & { id: string },
  options: { isAddMaterialsPage?: boolean; defaultFolderId?: string } = {},
) {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  let actions: ReturnType<typeof useSubmissionEditorActions>;
  function Harness() {
    const [selectedItem, setSelectedItem] = useState(initialItem);
    const [, setModalOpen] = useState(true);
    actions = useSubmissionEditorActions({
      reserveId, isReadOnly: false, isSearching: false,
      isAddMaterialsPage: options.isAddMaterialsPage ?? false,
      defaultFolderId: options.defaultFolderId,
      editingItem: selectedItem, setEditingItem: setSelectedItem, setModalOpen, markChanged: vi.fn(),
    });
    return null;
  }
  act(() => root.render(<Harness />));
  return { get actions() { return actions; }, unmount: () => { act(() => root.unmount()); container.remove(); } };
}

describe('useSubmissionEditorActions', () => {
  let mounted: ReturnType<typeof mountActions> | undefined;

  beforeEach(() => {
    vi.clearAllMocks();
    useReserveStore.setState({ reserves: [] });
  });

  afterEach(() => {
    mounted?.unmount();
    mounted = undefined;
    useReserveStore.setState({ reserves: [] });
    vi.restoreAllMocks();
  });

  it('rechecks the current edit capability when a modal save runs', () => {
    const reserveId = addReserve([{
      id: 'server-item', backendItemId: 'folio-1', title: 'Original title', materialType: 'book', status: 'draft',
      capabilities: { edit: true, delete: true, move: true, reorder: true },
    }]);
    mounted = mountActions(reserveId, editingItem);

    act(() => useReserveStore.getState().updateItem(reserveId, 'server-item', {
      capabilities: { edit: false, delete: true, move: true, reorder: true },
    }));
    let result: boolean | undefined;
    act(() => { result = mounted?.actions.handleSaveItem(itemData); });

    expect(result).toBe(false);
    expect(useReserveStore.getState().getReserveById(reserveId)?.items[0].title).toBe('Original title');
    expect(notify.error).toHaveBeenCalledWith('This item can no longer be edited.');
    expect(notify.success).not.toHaveBeenCalled();
  });

  it('shows only the ambiguity error when a modal add targets an ambiguous default folder', () => {
    const reserveId = addReserve([]);
    const ambiguousFolder: CourseFolder = {
      id: 'ambiguous-folder', title: 'Shared folder', ambiguous: true, isOpen: true, itemIds: [],
    };
    act(() => useReserveStore.getState().updateReserve(reserveId, {
      folders: [ambiguousFolder], layout: [{ kind: 'folder', id: ambiguousFolder.id }],
    }));
    mounted = mountActions(reserveId, undefined, {
      isAddMaterialsPage: true, defaultFolderId: ambiguousFolder.id,
    });

    let result: boolean | undefined;
    act(() => { result = mounted?.actions.handleSaveItem(itemData); });

    expect(result).toBe(false);
    expect(notify.error).toHaveBeenCalledTimes(1);
    expect(notify.error).toHaveBeenCalledWith('Items can\'t be added to "Shared folder" because this folder is ambiguous.');
    expect(notify.error).not.toHaveBeenCalledWith('This item is already in your reserve list.');
  });

  it('leaves every item and folder untouched when clear-all includes a locked item', () => {
    const items: CourseItem[] = [
      {
        id: 'editable-item', title: 'Editable synthetic item', materialType: 'book', status: 'draft',
      },
      {
        id: 'locked-item', backendItemId: 'folio-2', title: 'Locked synthetic item', materialType: 'article', status: 'draft',
        lock: { locked: true, reason: 'Library staff are updating this item.' },
        capabilities: { edit: false, delete: false, move: false, reorder: false },
      },
    ];
    const reserveId = addReserve(items);
    mounted = mountActions(reserveId);
    vi.spyOn(window, 'confirm').mockReturnValue(true);

    let result: boolean | undefined;
    act(() => { result = mounted?.actions.itemHandlers.handleClearAll(2, 0); });

    expect(result).toBe(false);
    expect(useReserveStore.getState().getReserveById(reserveId)?.items).toEqual(items);
    expect(notify.error).toHaveBeenCalledWith('Library staff are updating this item.');
    expect(notify.success).not.toHaveBeenCalled();
  });

  it('rechecks the current move capability when removing an item from a folder', () => {
    const folder: CourseFolder = { id: 'folder-a', title: 'Reading list', isOpen: true, itemIds: ['server-item'] };
    const reserveId = addReserve([{
      id: 'server-item', backendItemId: 'folio-1', title: 'Synthetic server item', materialType: 'book', status: 'draft',
      folderId: folder.id, lock: { locked: true, reason: 'Library staff are updating this item.' },
      capabilities: { edit: true, delete: true, move: true, reorder: true },
    }], [folder]);
    mounted = mountActions(reserveId);
    act(() => useReserveStore.getState().updateItem(reserveId, 'server-item', {
      capabilities: { edit: true, delete: true, move: false, reorder: true },
    }));
    const beforeAction = useReserveStore.getState().getReserveById(reserveId);

    let result: boolean | undefined;
    act(() => { result = mounted?.actions.wrappedRemoveItemFromFolder(reserveId, 'server-item'); });

    expect(result).toBe(false);
    expect(useReserveStore.getState().getReserveById(reserveId)).toEqual(beforeAction);
    expect(notify.error).toHaveBeenCalledWith('Library staff are updating this item.');
    expect(notify.success).not.toHaveBeenCalled();
  });

  it('returns false without feedback when a move does not change the layout', () => {
    const reserveId = addReserve([{
      id: 'browser-item', title: 'Synthetic browser item', materialType: 'book', status: 'draft',
    }]);
    mounted = mountActions(reserveId);

    let result: boolean | undefined;
    act(() => { result = mounted?.actions.wrappedMoveTo(reserveId, 'browser-item', { end: true }); });

    expect(result).toBe(false);
    expect(notify.error).not.toHaveBeenCalled();
    expect(notify.success).not.toHaveBeenCalled();
  });
});
