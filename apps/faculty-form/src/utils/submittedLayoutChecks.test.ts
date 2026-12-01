import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CourseFolder, CourseItem, CourseReserve } from '@/store/courseReservesStore';
import { useReserveStore } from '@/store/useReserveStore';
import { getLayoutState } from '@/store/reserve/layoutState';
import { deleteFolder, move, moveOutOfFolder, moveTo, type ListLayoutState } from '@/utils/listLayout';
import { folderChangeRefusal, itemControlState, layoutChangeRefusal } from './submittedLayoutChecks';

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

const allCapabilities = { edit: true, delete: true, move: true, reorder: true };

function makeItem(id: string, options: { server?: boolean; move?: boolean; reorder?: boolean } = {}): CourseItem {
  return {
    id,
    title: `Synthetic ${id}`,
    materialType: 'book',
    status: 'draft',
    ...(options.server ? {
      backendItemId: `folio-${id}`,
      capabilities: { ...allCapabilities, move: options.move ?? true, reorder: options.reorder ?? true },
      ...(options.move === false ? { lock: { locked: true, reason: `${id} is locked for editing.` } } : {}),
    } : {}),
  };
}

function makeFolder(id: string, itemIds: string[] = [], ambiguous = false): CourseFolder {
  return { id, title: `Synthetic ${id}`, isOpen: true, itemIds, ambiguous };
}

function makeReserve(
  items: CourseItem[],
  folders: CourseFolder[] = [],
  rootOrder?: ListLayoutState['layout'],
  extras: Partial<CourseReserve> = {},
): CourseReserve {
  const id = useReserveStore.getState().addReserve({
    courseCode: 'BIO 220', courseTitle: 'Synthetic Ecology', section: '01', instructors: 'Test Faculty',
    term: 'Fall 2026', status: 'submitted', items, folders,
    layout: rootOrder ?? [
      ...folders.map((folder) => ({ kind: 'folder' as const, id: folder.id })),
      ...items.filter((item) => !item.folderId).map((item) => ({ kind: 'item' as const, id: item.id })),
    ],
    canEdit: true,
    ...extras,
  });
  return useReserveStore.getState().getReserveById(id)!;
}

function makeLayout(items: CourseItem[], folders: CourseFolder[] = [], order?: ListLayoutState['layout']) {
  return getLayoutState(makeReserve(items, folders, order));
}

type LayoutScenario = {
  name: string;
  movedId: string;
  requestCanEdit?: boolean;
  refusal?: string;
  create: () => { before: ListLayoutState; after: ListLayoutState };
};

const layoutScenarios: LayoutScenario[] = [
  {
    name: 'refuses a locked item moved into another container',
    movedId: 'server-item',
    refusal: 'server-item is locked for editing.',
    create: () => {
      const before = makeLayout([makeItem('server-item', { server: true, move: false })], [makeFolder('folder-a')]);
      return { before, after: moveTo(before, 'server-item', { intoFolder: 'folder-a' }) };
    },
  },
  {
    name: 'allows reordering an item in its container when reorder is allowed',
    movedId: 'server-item',
    create: () => {
      const before = makeLayout([
        makeItem('server-item', { server: true, move: false, reorder: true }), makeItem('other-item'),
      ]);
      return { before, after: move(before, 'server-item', 'down') };
    },
  },
  {
    name: 'refuses reordering an item inside an ambiguous folder',
    movedId: 'server-item',
    refusal: 'The library needs to tidy this folder. To change it, send a message.',
    create: () => {
      const folder = makeFolder('ambiguous-folder', ['server-item', 'other-item'], true);
      const before = makeLayout([
        { ...makeItem('server-item', { server: true }), folderId: folder.id },
        { ...makeItem('other-item'), folderId: folder.id },
      ], [folder]);
      return { before, after: move(before, 'server-item', 'down') };
    },
  },
  {
    name: 'refuses moving an item into an ambiguous folder',
    movedId: 'browser-item',
    refusal: 'The library needs to tidy this folder. To change it, send a message.',
    create: () => {
      const before = makeLayout([makeItem('browser-item')], [makeFolder('ambiguous-folder', [], true)]);
      return { before, after: moveTo(before, 'browser-item', { intoFolder: 'ambiguous-folder' }) };
    },
  },
  {
    name: 'refuses moving an item out of an ambiguous folder',
    movedId: 'browser-item',
    refusal: 'The library needs to tidy this folder. To change it, send a message.',
    create: () => {
      const folder = makeFolder('ambiguous-folder', ['browser-item'], true);
      const before = makeLayout([{ ...makeItem('browser-item'), folderId: folder.id }], [folder]);
      return { before, after: moveOutOfFolder(before, 'browser-item') };
    },
  },
  {
    name: 'allows moving a folder in the root order when a member is locked',
    movedId: 'folder-a',
    create: () => {
      const folder = makeFolder('folder-a', ['locked-item']);
      const before = makeLayout([
        { ...makeItem('locked-item', { server: true, move: false }), folderId: folder.id }, makeItem('root-item'),
      ], [folder], [{ kind: 'folder', id: folder.id }, { kind: 'item', id: 'root-item' }]);
      return { before, after: moveTo(before, 'folder-a', { after: 'root-item' }) };
    },
  },
  {
    name: 'allows deleting a folder with an unlocked member',
    movedId: 'folder-a',
    create: () => {
      const folder = makeFolder('folder-a', ['browser-item']);
      const before = makeLayout([{ ...makeItem('browser-item'), folderId: folder.id }], [folder]);
      return { before, after: deleteFolder(before, 'folder-a') };
    },
  },
  {
    name: 'refuses deleting a folder with a locked member',
    movedId: 'folder-a',
    refusal: 'locked-item is locked for editing.',
    create: () => {
      const folder = makeFolder('folder-a', ['locked-item']);
      const before = makeLayout([
        { ...makeItem('locked-item', { server: true, move: false }), folderId: folder.id },
      ], [folder]);
      return { before, after: deleteFolder(before, 'folder-a') };
    },
  },
  {
    name: 'allows a browser-only item with request permission',
    movedId: 'browser-item',
    create: () => {
      const before = makeLayout([makeItem('browser-item'), makeItem('other-item')]);
      return { before, after: move(before, 'browser-item', 'down') };
    },
  },
  {
    name: 'refuses when the request is not editable',
    movedId: 'browser-item',
    requestCanEdit: false,
    refusal: 'This request can no longer be edited.',
    create: () => {
      const before = makeLayout([makeItem('browser-item'), makeItem('other-item')]);
      return { before, after: move(before, 'browser-item', 'down') };
    },
  },
];

describe('submitted layout checks', () => {
  beforeEach(() => {
    localStorage.clear();
    useReserveStore.setState({ reserves: [] });
  });

  it.each(layoutScenarios)('$name', ({ create, movedId, requestCanEdit = true, refusal }) => {
    const { before, after } = create();
    expect(layoutChangeRefusal(before, after, movedId, requestCanEdit)).toBe(refusal);
  });

  it.each([
    {
      name: 'keeps reorder arrows for a locked item inside its ordinary folder',
      create: () => {
        const folder = makeFolder('week-1', ['before', 'locked', 'after']);
        const layout = makeLayout([
          { ...makeItem('before'), folderId: folder.id },
          { ...makeItem('locked', { server: true, move: false, reorder: true }), folderId: folder.id },
          { ...makeItem('after'), folderId: folder.id },
        ], [folder, makeFolder('other-folder')]);
        return { layout, itemId: 'locked' };
      },
      expected: {
        canMoveUp: true,
        canMoveDown: true,
        moveOutRefusal: 'locked is locked for editing.',
        addFolderIds: [],
        reorderOnlyIn: 'Synthetic week-1',
      },
    },
    {
      name: 'keeps reorder arrows for a locked item in the root list',
      create: () => ({
        layout: makeLayout([
          makeItem('before'),
          makeItem('locked', { server: true, move: false, reorder: true }),
          makeItem('after'),
        ], [makeFolder('ordinary')]),
        itemId: 'locked',
      }),
      expected: {
        canMoveUp: true,
        canMoveDown: true,
        moveOutRefusal: undefined,
        addFolderIds: [],
        reorderOnlyIn: 'the list',
      },
    },
    {
      name: 'omits ambiguous folders while keeping ordinary destinations',
      create: () => ({
        layout: makeLayout([makeItem('browser-item')], [
          makeFolder('ambiguous', [], true),
          makeFolder('ordinary'),
        ]),
        itemId: 'browser-item',
      }),
      expected: { addFolderIds: ['ordinary'] },
    },
    {
      name: 'refuses all movement for an item inside an ambiguous folder',
      create: () => {
        const folder = makeFolder('ambiguous', ['inside', 'after'], true);
        return {
          layout: makeLayout([
            { ...makeItem('inside'), folderId: folder.id },
            { ...makeItem('after'), folderId: folder.id },
          ], [folder]),
          itemId: 'inside',
        };
      },
      expected: {
        canMoveUp: false,
        canMoveDown: false,
        moveOutRefusal: 'The library needs to tidy this folder. To change it, send a message.',
        addFolderIds: [],
      },
    },
    {
      name: 'allows a browser-only item based on request permission',
      create: () => ({
        layout: makeLayout([
          makeItem('before'),
          makeItem('browser-item'),
          makeItem('after'),
        ], [makeFolder('ordinary')]),
        itemId: 'browser-item',
      }),
      expected: {
        canMoveUp: true,
        canMoveDown: true,
        addFolderIds: ['ordinary'],
        reorderOnlyIn: undefined,
      },
    },
  ])('computes item controls: $name', ({ create, expected }) => {
    const { layout, itemId } = create();
    expect(itemControlState(layout, itemId, true)).toMatchObject(expected);
  });

  it.each([
    {
      name: 'refuses a locked member',
      folder: makeFolder('folder-a', ['locked-item']),
      items: [{ ...makeItem('locked-item', { server: true, move: false }), folderId: 'folder-a' }],
      expected: 'locked-item is locked for editing.',
    },
    {
      name: 'refuses an ambiguous folder',
      folder: makeFolder('folder-a', [], true),
      items: [],
      expected: 'The library needs to tidy this folder. To change it, send a message.',
    },
    {
      name: 'refuses a case-variant duplicate name',
      folder: { ...makeFolder('folder-a'), title: 'Week 1' },
      items: [],
      extraFolders: [{ ...makeFolder('folder-b'), title: 'week 1' }],
      expected: 'A folder named "week 1" already exists.',
    },
    {
      name: 'allows an ordinary folder',
      folder: makeFolder('folder-a'),
      items: [],
      expected: undefined,
    },
    {
      name: 'uses the request lock reason',
      folder: makeFolder('folder-a'),
      items: [],
      lockReason: 'Staff are reviewing this request.',
      requestCanEdit: false,
      expected: 'Staff are reviewing this request.',
    },
  ])('$name', ({ folder, items, extraFolders = [], lockReason, requestCanEdit = true, expected }) => {
    const reserve = makeReserve(items, [folder, ...extraFolders], undefined, { lockReason });
    expect(folderChangeRefusal(reserve, folder.id, requestCanEdit)).toBe(expected);
  });
});
