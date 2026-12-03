import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CourseItem, CourseReserve, FolioLocation } from '@/store/reserve/types';
import type { BackendSubmission } from '@/store/reserve/submissionMapping';
import type { FacultyItemWire } from '@/store/reserve/facultyItemMapping';
import type { OrganizedContent } from '@/utils/contentSearch';
import { buildSubmissionPayload } from './submissionPayload';
import { createSubmissionHandlers } from './submissionHandlers';
import { mapSubmissionDetailItem, mapSubmissionIndexItem } from '@/store/reserve/submissionMapping';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import { useReserveStore } from '@/store/useReserveStore';
import { notify } from '@/services/notify';
import { useDraftStore } from '@/store/draftStore';
import { useAddedMaterialsVisitStore } from '@/store/addedMaterialsVisitStore';
import { useServerDraftSync } from '@/hooks/useServerDraftSync';
import { SubmissionDetailItemsTable } from '@/components/SubmissionDetailItemsTable';

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/services/apiClient', () => ({ default: api }));

vi.mock('@/services/notify', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/notify')>();
  return { ...actual, notify: { success: vi.fn(), error: vi.fn(), info: vi.fn() } };
});

vi.mock('@/config/endpoints', () => ({
  API_ENDPOINTS: {
    COURSE_RESERVES: {
      BASE_URL: 'https://api.test',
      FACULTY_SUBMISSION_INDEX: '/faculty-submission/index',
      FACULTY_SUBMISSION_UPDATE: '/faculty-submission/:uuid',
    },
  },
  DEFAULT_CONFIG: {},
}));

vi.hoisted(() => {
  const values: Record<string, string> = {};
  // @ts-expect-error Vitest exposes vi while evaluating hoisted mocks.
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

const submittedSaveContract = JSON.parse(readFileSync(
  resolve(__dirname, '../test/submittedSaveContract.json'),
  'utf8',
)) as { request: Record<string, unknown>; response: BackendSubmission };

type ResourceData = Omit<Partial<CourseItem>, 'journalTitle'> & {
  journalTitle?: string | null;
  journal?: string | null;
  libraryNotes?: string;
};

interface ItemSpec {
  id: number;
  title: string;
  authors: string;
  materialType: CourseItem['materialType'];
  isReuse: boolean;
  folderName: string | null;
  displayOrder: number;
  positionInFolder: number | null;
  journalTitle?: string;
  journal?: string;
  sourceResourceId?: string;
}
const specs: ItemSpec[] = [
  { id: 601, title: 'Climate Systems', authors: 'A. Example', materialType: 'book', isReuse: false, folderName: 'Week 1', displayOrder: 0, positionInFolder: 2, journalTitle: 'Canonical Journal' },
  { id: 602, title: 'Rainfall Patterns', authors: 'B. Example', materialType: 'article', isReuse: true, folderName: 'Week 1', displayOrder: 1, positionInFolder: 0, journal: 'Alias Journal' },
  { id: 603, title: 'Ocean Currents', authors: 'C. Example', materialType: 'chapter', isReuse: false, folderName: 'Week 1', displayOrder: 2, positionInFolder: 1, journalTitle: 'Stale JournalTitle', journal: 'Persisted Journal' },
  { id: 604, title: 'Coastal Survey', authors: 'D. Example', materialType: 'video', isReuse: true, folderName: null, displayOrder: 3, positionInFolder: null, journalTitle: 'Coastal Media Journal' },
  { id: 605, title: 'Weather Models', authors: 'E. Example', materialType: 'website', isReuse: false, folderName: null, displayOrder: 4, positionInFolder: null, journalTitle: 'Weather Journal', sourceResourceId: 'local-resource-605' },
];

const location = (id: string, name: string, code: string): FolioLocation => ({ id, name, code });
const temporaryLocation = location('temporary-1', 'Temporary', 'TEMP');
const permanentLocation = location('permanent-1', 'Permanent', 'PERM');

function resourceData(spec: ItemSpec): ResourceData {
  const resourceId = String(spec.id);
  const barcode = `BC${resourceId}`;
  const callNumber = `QA ${resourceId} .T1`;

  return {
    title: spec.title,
    authors: spec.authors,
    materialType: spec.materialType,
    status: 'pending',
    isbn: `9780000000${resourceId}`,
    publisher: `Publisher ${resourceId}`,
    publicationYear: '2024',
    edition: '2nd edition',
    oclcNumber: `OCLC-${resourceId}`,
    pages: '17-20',
    chapterTitle: `Chapter ${resourceId}`,
    copy: '1',
    ...(spec.journalTitle !== undefined ? { journalTitle: spec.journalTitle } : {}),
    ...(spec.journal !== undefined ? { journal: spec.journal } : {}),
    volume: '12',
    issue: '3',
    notes: `Resource data note ${resourceId}`,
    doi: `10.1000/synthetic-${resourceId}`,
    issn: '1234-5678',
    url: `https://example.test/item/${resourceId}`,
    displayStartDate: '2026-09-01',
    displayEndDate: '2026-12-15',
    ...(spec.isReuse ? {
      barcode,
      callNumber,
      instanceId: `folio-instance-${resourceId}`,
      holdingsId: `folio-holdings-${resourceId}`,
      instanceHrid: `in000${resourceId}`,
      temporaryLocationId: temporaryLocation.id,
      temporaryLocationObject: temporaryLocation,
      permanentLocationId: permanentLocation.id,
      permanentLocationObject: permanentLocation,
    } : {}),
    libraryNotes: `Internal library note ${resourceId}`,
  };
}

function indexItem(spec: ItemSpec): FacultyItemWire {
  const data = resourceData(spec);
  return {
    kind: 'new',
    id: spec.id,
    folder_id: spec.folderName ? 701 : null,
    folder_name: spec.folderName,
    position: spec.positionInFolder,
    display_order: spec.displayOrder,
    is_reuse: spec.isReuse,
    status: 'pending',
    title: spec.title,
    authors: spec.authors,
    material_type: spec.materialType,
    assignedPages: '17-20',
    faculty_notes: `Faculty note ${spec.id}`,
    barcode: spec.isReuse ? `BC${spec.id}` : null,
    call_number: spec.isReuse ? `QA ${spec.id} .T1` : null,
    eds: data.eds ?? null,
    source_resource_id: spec.sourceResourceId || (spec.isReuse ? `source-resource-${spec.id}` : null),
    source_folio_instance_id: spec.isReuse ? `source-folio-${spec.id}` : null,
    instance_id: spec.isReuse ? `folio-instance-${spec.id}` : null,
    holdings_id: spec.isReuse ? `folio-holdings-${spec.id}` : null,
    temporary_location: spec.isReuse ? { id: 'temporary-1', name: 'Temporary', code: 'TEMP' } : null,
    permanent_location: spec.isReuse ? { id: 'permanent-1', name: 'Permanent', code: 'PERM' } : null,
    lock: { locked: false, kind: null, reason: null },
    capabilities: { edit: true, delete: true, move: true, reorder: true },
    journalTitle: spec.journal !== undefined ? spec.journal : spec.journalTitle ?? null,
    publisher: data.publisher ?? null,
    publicationYear: data.publicationYear ?? null,
    isbn: data.isbn ?? null,
    issn: data.issn ?? null,
    doi: data.doi ?? null,
    edition: data.edition ?? null,
    oclcNumber: data.oclcNumber ?? null,
    volume: data.volume ?? null,
    issue: data.issue ?? null,
    pages: data.pages ?? null,
    url: data.url ?? null,
    displayStartDate: data.displayStartDate ?? null,
    displayEndDate: data.displayEndDate ?? null,
    instance_hrid: spec.isReuse ? `in000${spec.id}` : null,
    chapter_title: data.chapterTitle ?? null,
    copy: data.copy ?? null,
    temporary_location_id: spec.isReuse ? 'temporary-1' : null,
    permanent_location_id: spec.isReuse ? 'permanent-1' : null,
  };
}

function backendSubmission(status: 'draft' | 'submitted' = 'draft'): BackendSubmission {
  const rows = specs.map(indexItem);
  const folderItems = rows.filter((item) => item.folder_id === 701)
    .sort((left, right) => (left.position ?? 0) - (right.position ?? 0));
  const unfolderedItems = rows.filter((item) => item.folder_id === null);

  return {
    submission_uuid: 'submission-ff055',
    course_code: 'BIO 220',
    course_title: 'Ecology',
    section: '01',
    faculty_display_name: 'Test Faculty',
    term_code: '2026FA',
    status,
    updated_at: '2026-08-01T12:00:00Z',
    draft_version: 4,
    submission_notes: 'Faculty submission note',
    needed_by_date: '2026-12-01',
    can_edit: true,
    folders: [{ folder_id: 701, name: 'Week 1', display_order: 0, ambiguous: false, items: folderItems }],
    unfoldered_items: unfolderedItems,
  };
}

function expectedDraftResource(spec: ItemSpec) {
  return {
    publicationYear: '2024',
    edition: '2nd edition',
    oclcNumber: `OCLC-${spec.id}`,
    pages: '17-20',
    chapterTitle: `Chapter ${spec.id}`,
    copy: '1',
    ...(spec.isReuse ? {
      instanceId: `folio-instance-${spec.id}`,
      instanceHrid: `in000${spec.id}`,
      holdingsId: `folio-holdings-${spec.id}`,
      temporaryLocationId: 'temporary-1',
      temporaryLocationObject: temporaryLocation,
      permanentLocationId: 'permanent-1',
      permanentLocationObject: permanentLocation,
    } : {}),
  };
}

function organizedContent(reserve: CourseReserve): OrganizedContent {
  const items = new Map(reserve.items.map((item) => [item.id, item]));
  const folders = reserve.folders.map((folder) => ({
    ...folder,
    items: folder.itemIds.map((id) => items.get(id)).filter((item): item is CourseItem => !!item),
  }));
  const foldersById = new Map(folders.map((folder) => [folder.id, folder]));

  return {
    folders,
    ungroupedItems: reserve.items.filter((item) => !item.folderId),
    mixedContent: reserve.layout.map((entry, position) => entry.kind === 'folder'
      ? { type: 'folder', folder: foldersById.get(entry.id)!, position }
      : { type: 'item', item: items.get(entry.id)!, position }),
  };
}

function DraftReplacementHarness({
  onReady,
}: {
  onReady: (sync: ReturnType<typeof useServerDraftSync>) => void;
}) {
  const reserve = useReserveStore((state) => state.reserves.find((item) => item.id === 'reserve-local'));
  const sync = useServerDraftSync('reserve-local', reserve, { autoSaveEnabled: false });
  React.useEffect(() => onReady(sync), [onReady, sync]);
  return null;
}

describe('submitted item load and payload round-trip', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('fetch', vi.fn());
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [] });
    useAddedMaterialsVisitStore.setState({ itemsByReserve: {} });
  });

  afterEach(() => {
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [] });
    useAddedMaterialsVisitStore.setState({ itemsByReserve: {} });
  });

  it('filters legacy reuse rows from the shared save payload but keeps reused new rows', () => {
    const submission = {
      submission_uuid: 'submission-legacy-filter',
      course_code: 'BIO 220',
      course_title: 'Ecology',
      section: '01',
      faculty_display_name: 'Test Faculty',
      term_code: '2026FA',
      status: 'draft',
      updated_at: '2026-08-01T12:00:00Z',
      can_edit: true,
      folders: [{
        folder_id: 701,
        name: 'Week 1',
        display_order: 0,
        ambiguous: false,
        items: [
          facultyItem('new', 606, { is_reuse: true }),
          facultyItem('reuse', 606),
        ],
      }],
      unfoldered_items: [],
    } as unknown as BackendSubmission;
    const reserve = mapSubmissionDetailItem(submission);

    const payload = buildSubmissionPayload(reserve, false);

    expect(payload.resources).toHaveLength(1);
    expect(payload.resources[0].resource_data.id).toBe('material-new-606');
    expect(payload.items.map((item) => item.id)).toEqual(['material-new-606']);
    expect(payload.folders[0].items.map((item) => item.id)).toEqual(['material-new-606']);
    expect(payload.displayOrder).toEqual([{ type: 'folder', id: 'folder-701', displayPosition: 0 }]);
  });

  it('uses backend ids for new-item message counts and no count for legacy reuse', async () => {
    const reserve = mapSubmissionDetailItem({
      submission_uuid: 'submission-message-identity',
      course_code: 'BIO 220',
      course_title: 'Ecology',
      faculty_display_name: 'Test Faculty',
      term_code: '2026FA',
      status: 'submitted',
      updated_at: '2026-08-01T12:00:00Z',
      can_edit: true,
      folders: [],
      unfoldered_items: [facultyItem('new', 607), facultyItem('reuse', 607)],
    } as unknown as BackendSubmission);
    const getItemMessageCount = vi.fn(() => 0);
    const getItemUnreadCount = vi.fn(() => 0);
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root = createRoot(container);

    try {
      await act(async () => root.render(React.createElement(SubmissionDetailItemsTable, {
        reserve,
        onItemMessage: vi.fn(async () => {}),
        getItemMessageCount,
        getItemUnreadCount,
        onAddMaterials: vi.fn(),
      })));

      expect(getItemMessageCount.mock.calls).toEqual([[607]]);
      expect(getItemUnreadCount.mock.calls).toEqual([[607]]);
    } finally {
      act(() => root.unmount());
      container.remove();
    }
  });

  it('replaces a server draft with complete faculty-safe items and keeps create payload fields', async () => {
    const submission = backendSubmission('draft');
    const ebook = submission.folders?.flatMap((folder) => folder.items || []).find((item) => item.id === 601);
    if (!ebook) throw new Error('Missing synthetic Ebook fixture');
    ebook.material_type = 'ebook';
    ebook.assignedPages = '12-16';
    api.get.mockResolvedValue({ data: { items: [submission], meta: { totalCount: 1 } } });
    const staleReserve: CourseReserve = {
      id: 'reserve-local',
      submissionUuid: submission.submission_uuid,
      draftVersion: 3,
      courseCode: 'BIO 220',
      courseTitle: 'Ecology',
      section: '01',
      instructors: 'Test Faculty',
      term: '2026FA',
      status: 'draft',
      items: [{ id: 'old-item', title: 'Stale local item', materialType: 'book', status: 'draft' }],
      folders: [],
      layout: [{ kind: 'item', id: 'old-item' }],
      lastUpdated: 'Aug 1, 2026',
    };
    useReserveStore.setState({ reserves: [staleReserve] });

    let sync: ReturnType<typeof useServerDraftSync> | undefined;
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root = createRoot(container);
    const captureSync = (value: ReturnType<typeof useServerDraftSync>) => { sync = value; };
    act(() => root.render(React.createElement(DraftReplacementHarness, { onReady: captureSync })));

    try {
      await act(async () => {
        if (!sync) throw new Error('Draft sync hook did not mount');
        expect(await sync.loadLatestVersion()).toBe(true);
      });

      expect(api.get).toHaveBeenCalledWith('https://api.test/faculty-submission/index?per-page=50&page=1');
      const replacement = useReserveStore.getState().getReserveById('reserve-local');
      if (!replacement) throw new Error('Draft replacement was not stored');
      expect(replacement.submissionNotes).toBe('Faculty submission note');
      expect(replacement.neededByDate).toBe('2026-12-01');
      expect.soft(replacement.items.find((item) => item.backendItemId === '601')?.journalTitle).toBe('Canonical Journal');
      expect.soft(replacement.items.find((item) => item.backendItemId === '602')?.journalTitle).toBe('Alias Journal');
      expect.soft(replacement.items.find((item) => item.backendItemId === '603')?.journalTitle).toBe('Persisted Journal');

      for (const spec of specs) {
        const item = replacement.items.find((candidate) => candidate.backendItemId === String(spec.id));
        if (!item) throw new Error(`Missing loaded item ${spec.id}`);
        expect.soft(item).toMatchObject(expectedDraftResource(spec));
        expect.soft(item).not.toHaveProperty('copiedItem');
        expect.soft(item.notes).toBe(`Faculty note ${spec.id}`);
        expect.soft(item.libraryNotes).toBeUndefined();
        expect.soft(item).not.toHaveProperty('staff_notes');
        expect.soft(item).not.toHaveProperty('internal_note');
      }

      expect.soft(replacement.items.map((item) => item.id)).toEqual([
        'material-new-602', 'material-new-603', 'material-new-601', 'material-new-604', 'material-new-605',
      ]);
      expect.soft(replacement.folders[0].itemIds).toEqual(['material-new-602', 'material-new-603', 'material-new-601']);
      expect(replacement.items.find((item) => item.backendItemId === '601'))
        .toMatchObject({ materialType: 'ebook', assignedPages: '12-16' });

      const payload = JSON.parse(JSON.stringify(buildSubmissionPayload(replacement, false)));
      expect(payload.resources.find((row: { resource_data: { id: string } }) => (
        row.resource_data.id === 'material-new-601'
      ))?.assignedPages).toBe('12-16');
      for (const spec of specs) {
        const resource = payload.resources.find((candidate: { resource_data: { id: string } }) => (
          candidate.resource_data.id === `material-new-${spec.id}`
        ));
        if (!resource) throw new Error(`Missing create payload resource ${spec.id}`);
        const original = resourceData(spec);
        const expectedJournal = original.journal !== undefined ? original.journal : original.journalTitle;
        expect(resource.is_reuse).toBe(spec.isReuse);
        expect(resource.faculty_notes).toBe(`Faculty note ${spec.id}`);
        expect.soft(resource.resource_data).toMatchObject(expectedDraftResource(spec));
        expect.soft(resource.resource_data).not.toHaveProperty('copiedItem');
        expect.soft(resource.resource_data).toMatchObject({
          isbn: original.isbn,
          publisher: original.publisher,
          url: original.url,
          displayStartDate: original.displayStartDate,
          displayEndDate: original.displayEndDate,
          journalTitle: expectedJournal,
          notes: `Faculty note ${spec.id}`,
        });
        expect(resource.source_resource_id).toBe(spec.sourceResourceId || (spec.isReuse ? `source-resource-${spec.id}` : null));
        expect.soft(resource.resource_data).not.toHaveProperty('libraryNotes');
      }

      const sourceItem = replacement.items.find((item) => item.backendItemId === '605');
      expect(sourceItem?.sourceResourceId).toBe('local-resource-605');
      expect(sourceItem?.holdingsId).toBeUndefined();
    } finally {
      act(() => root.unmount());
      container.remove();
    }
  });

  it('keeps submission notes and needed-by dates in the faculty index mapping', () => {
    const reserve = mapSubmissionIndexItem(backendSubmission());

    expect(reserve.submissionNotes).toBe('Faculty submission note');
    expect(reserve.neededByDate).toBe('2026-12-01');
  });

  it('clones mapped items without server identities or lock state and keeps source values', () => {
    const source = adoptSubmittedServerReserve(mapSubmissionDetailItem(backendSubmission('submitted')));
    useReserveStore.setState({ reserves: [source] });

    const cloneId = useReserveStore.getState().cloneReserve(source.id, {
      courseCode: 'BIO 221', courseTitle: 'Ecology II', section: '02', instructors: 'Test Faculty', term: '2027SP',
    });
    const clone = useReserveStore.getState().getReserveById(cloneId);
    if (!clone) throw new Error('Cloned reserve was not stored');
    const reusedNewItem = clone.items.find((item) => item.title === 'Rainfall Patterns');
    if (!reusedNewItem) throw new Error('Cloned reuse item was not stored');

    expect(clone).not.toHaveProperty('submissionUuid');
    expect(clone).not.toHaveProperty('submittedBaseline');
    expect(clone).not.toHaveProperty('draftVersion');
    expect(clone).not.toHaveProperty('courseAssignmentId');
    expect(clone.folders[0]).not.toHaveProperty('backendFolderId');
    expect(clone.folders[0]).not.toHaveProperty('ambiguous');
    expect(reusedNewItem).not.toHaveProperty('backendItemId');
    expect(reusedNewItem).not.toHaveProperty('backendKind');
    expect(reusedNewItem).not.toHaveProperty('lock');
    expect(reusedNewItem).not.toHaveProperty('capabilities');
    expect(reusedNewItem).toMatchObject({
      isReuse: true,
      sourceResourceId: 'source-resource-602',
      sourceFolioInstanceId: 'source-folio-602',
      instanceId: 'folio-instance-602',
    });
    const clonedPayload = buildSubmissionPayload(clone, false);
    const clonedReuse = clonedPayload.resources.find((resource) => resource.resource_data.title === 'Rainfall Patterns');
    expect(clonedReuse).toMatchObject({ is_reuse: true, source_folio_instance_id: 'source-folio-602' });
  });

  it.each([
    {
      description: 'a journal edit',
      editedJournal: 'Edited Synthetic Journal',
      savedJournal: 'Edited Synthetic Journal',
      expectedChange: 'Edited Synthetic Journal',
      reloadedJournal: 'Edited Synthetic Journal',
    },
    {
      description: 'an explicit journal clear',
      editedJournal: '',
      savedJournal: null,
      expectedChange: null,
      reloadedJournal: '',
    },
  ])('round-trips $description as an operation and sends nothing on the second save', async ({
    editedJournal, savedJournal, expectedChange, reloadedJournal,
  }) => {
    const setJournal = (journalTitle: string | null): BackendSubmission => ({
      ...submittedSaveContract.response,
      folders: submittedSaveContract.response.folders.map((entry) => ({
        ...entry,
        items: entry.items.map((item) => item.id === 301 ? { ...item, journalTitle } : item),
      })),
    });
    const loaded = adoptSubmittedServerReserve(mapSubmissionDetailItem(setJournal('Original Synthetic Journal')));
    const edited: CourseReserve = {
      ...loaded,
      items: loaded.items.map((item) => item.backendItemId === '301'
        ? { ...item, journalTitle: editedJournal }
        : item),
    };
    const savedResponse = setJournal(savedJournal);
    useReserveStore.setState({ reserves: [edited] });
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => savedResponse });
    vi.stubGlobal('fetch', fetchMock);
    const handlers = createSubmissionHandlers(vi.fn(), edited, organizedContent(edited), vi.fn());

    await expect(handlers.confirmSubmit(false)).resolves.toEqual({ success: true });

    const [, request] = fetchMock.mock.calls[0];
    const body = JSON.parse(String((request as RequestInit).body));
    expect(body.operations).toEqual([{
      op: 'change_item',
      kind: 'new',
      id: 301,
      changes: { journalTitle: expectedChange },
    }]);
    const reloaded = useReserveStore.getState().getReserveById(edited.id);
    expect(reloaded?.items.find((item) => item.backendItemId === '301')?.journalTitle).toBe(reloadedJournal);

    await expect(createSubmissionHandlers(vi.fn(), reloaded!, organizedContent(reloaded!), vi.fn())
      .confirmSubmit(false)).resolves.toEqual({ success: true });
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('round-trips mixed operations against the presented response contract before cleanup and navigation', async () => {
    const response = submittedSaveContract.response;
    expect(response.submission_uuid).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/);
    expect(response.folders[0].items.map(({ position, display_order }) => [position, display_order]))
      .toEqual([[0, 0], [1, 0], [2, 0]]);
    const createdResponseItem = response.folders.flatMap((entry) => entry.items).find((item) => item.id === 303);
    const movedResponseItem = response.folders.flatMap((entry) => entry.items).find((item) => item.id === 302);
    if (!createdResponseItem || !movedResponseItem) throw new Error('Missing synthetic contract items');
    const initialResponse: BackendSubmission = {
      ...response,
      folders: response.folders.map((entry) => ({
        ...entry,
        items: entry.items.filter((item) => item.id === 301).map((item) => ({
          ...item,
          position: 0,
          display_order: 0,
        })),
      })),
      unfoldered_items: [{
        ...movedResponseItem,
        folder_id: null,
        folder_name: null,
        position: null,
        display_order: 1,
      }],
    };
    const loaded = adoptSubmittedServerReserve({
      ...mapSubmissionDetailItem(initialResponse),
      access: 'proxy',
      proxyCanEdit: true,
      canEdit: true,
      assigneeStaffUserId: 'synthetic-editing-proxy-assignee',
    });
    const folder = loaded.folders[0];
    const createdItem: CourseItem = {
      id: 'client-created-item',
      title: 'Created synthetic item',
      authors: 'C. Example',
      materialType: 'book',
      status: 'draft',
      folderId: folder.id,
    };
    const reserve: CourseReserve = {
      ...loaded,
      items: [...loaded.items, createdItem].map((item) => item.backendItemId === '302'
        ? { ...item, folderId: folder.id }
        : item),
      folders: loaded.folders.map((entry) => entry.id === folder.id
        ? { ...entry, itemIds: [createdItem.id, 'material-new-301', 'material-new-302'] }
        : entry),
      layout: [{ kind: 'folder', id: folder.id }],
    };
    const otherReserve: CourseReserve = { ...loaded, id: 'synthetic-other-submission' };
    useReserveStore.setState({ reserves: [reserve, otherReserve] });
    useDraftStore.getState().setDraft(reserve.id, { uuid: reserve.id } as never);
    useDraftStore.getState().markAsChanged(reserve.id);
    const targetVisit = { id: createdItem.id, title: createdItem.title };
    const otherVisit = { id: 'other-item', title: 'Other reserve item' };
    useAddedMaterialsVisitStore.getState().add(reserve.id, targetVisit);
    useAddedMaterialsVisitStore.getState().add(otherReserve.id, otherVisit);

    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => response });
    vi.stubGlobal('fetch', fetchMock);
    const events: string[] = [];
    const expectedBaseline = adoptSubmittedServerReserve(mapSubmissionDetailItem(response)).submittedBaseline;
    let baselineAtToast: CourseReserve['submittedBaseline'];
    let itemIdsAtToast: string[] = [];
    vi.mocked(notify.success).mockImplementationOnce(() => {
      events.push('toast');
      const adopted = useReserveStore.getState().getReserveById(reserve.id);
      baselineAtToast = adopted?.submittedBaseline;
      itemIdsAtToast = adopted?.items.map((item) => item.id) || [];
    });
    let cleanupAtNavigation: unknown;
    const navigate = vi.fn((path: string) => {
      cleanupAtNavigation = {
        path,
        draft: useDraftStore.getState().getDraft(reserve.id),
        targetVisits: useAddedMaterialsVisitStore.getState().itemsByReserve[reserve.id],
        otherVisits: useAddedMaterialsVisitStore.getState().itemsByReserve[otherReserve.id],
      };
      events.push('navigate');
    });
    const handlers = createSubmissionHandlers(navigate, reserve, organizedContent(reserve), vi.fn());

    await expect(handlers.confirmSubmit(false)).resolves.toEqual({ success: true });

    const adopted = useReserveStore.getState().getReserveById(reserve.id);
    const [url, request] = fetchMock.mock.calls[0];
    const body = JSON.parse(String((request as RequestInit).body));
    expect(url).toBe(`https://api.test/faculty-submission/${response.submission_uuid}`);
    expect((request as RequestInit).method).toBe('PUT');
    expect(body).toEqual(submittedSaveContract.request);
    expect(events).toEqual(['toast', 'navigate']);
    expect(cleanupAtNavigation).toEqual({
      path: `/submission/${reserve.id}?refresh=true`,
      draft: undefined,
      targetVisits: undefined,
      otherVisits: [otherVisit],
    });
    expect(baselineAtToast).toEqual(expectedBaseline);
    expect(itemIdsAtToast).toEqual(['material-new-303', 'material-new-301', 'material-new-302']);
    expect(adopted?.folders[0].itemIds).toEqual(['material-new-303', 'material-new-301', 'material-new-302']);
    expect(adopted).toMatchObject({
      access: 'proxy',
      proxyCanEdit: true,
      canEdit: true,
      assigneeStaffUserId: 'synthetic-editing-proxy-assignee',
    });
    expect(notify.success).toHaveBeenCalledWith('Submitted changes saved');

    const secondHandlers = createSubmissionHandlers(navigate, adopted!, organizedContent(adopted!), vi.fn());
    await expect(secondHandlers.confirmSubmit(false)).resolves.toEqual({ success: true });
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledTimes(1);
  });

  it('keeps a local source id distinct from FOLIO ids and reuse detection', () => {
    const reserve = mapSubmissionDetailItem(backendSubmission('draft'));
    const item = reserve.items.find((candidate) => candidate.backendItemId === '605');
    if (!item) throw new Error('Missing local-source item');

    expect(item.sourceResourceId).toBe('local-resource-605');
    expect(item.holdingsId).toBeUndefined();
    const payload = JSON.parse(JSON.stringify(buildSubmissionPayload(reserve, false)));
    const resource = payload.resources.find((candidate: { resource_data: { id: string } }) => (
      candidate.resource_data.id === 'material-new-605'
    ));
    expect(resource).toMatchObject({ is_reuse: false, source_resource_id: 'local-resource-605' });
    expect(resource.resource_data.holdingsId).toBeUndefined();
  });

  it('keeps numeric source identities separate from instance identities in both save shapes', () => {
    const submission = backendSubmission();
    const sourceItem = submission.folders?.[0].items.find((item) => item.id === 601);
    if (!sourceItem) throw new Error('Missing source identity item');
    sourceItem.source_resource_id = 1701;
    sourceItem.source_folio_instance_id = 'source-instance-1701';
    sourceItem.instance_id = 'instance-data-1701';
    sourceItem.material_type = null;
    sourceItem.journalTitle = null;
    sourceItem.oclcNumber = null;
    sourceItem.eds = { dbId: null, an: 'synthetic-an', plink: null };
    sourceItem.temporary_location_id = 'temporary-source-id';
    sourceItem.temporary_location = { id: 'temporary-source-id', name: null, code: 'TMP' };

    const reserve = mapSubmissionDetailItem(submission);
    const item = reserve.items.find((candidate) => candidate.backendItemId === '601');
    expect(item).toMatchObject({
      sourceResourceId: '1701',
      sourceFolioInstanceId: 'source-instance-1701',
      instanceId: 'instance-data-1701',
      materialType: 'other',
      journalTitle: '',
      eds: { dbId: '', an: 'synthetic-an' },
      temporaryLocationId: 'temporary-source-id',
      temporaryLocationObject: { id: 'temporary-source-id', name: '', code: 'TMP' },
    });
    expect(item?.oclcNumber).toBeUndefined();
    expect(item?.eds).not.toHaveProperty('plink');
    const resource = buildSubmissionPayload(reserve, false).resources
      .find((candidate) => candidate.resource_data.id === 'material-new-601');
    expect(resource).toMatchObject({
      source_resource_id: '1701',
      source_folio_instance_id: 'source-instance-1701',
      resource_data: { instanceId: 'instance-data-1701' },
    });
  });

});

function facultyItem(
  kind: 'new' | 'reuse',
  id: number,
  overrides: Record<string, unknown> = {},
) {
  return {
    kind,
    id,
    folder_id: 701,
    folder_name: 'Week 1',
    position: null,
    display_order: 0,
    is_reuse: kind === 'reuse',
    status: 'pending',
    title: `Synthetic ${kind} item`,
    journalTitle: null,
    material_type: 'book',
    assignedPages: null,
    faculty_notes: null,
    barcode: null,
    call_number: null,
    eds: null,
    source_resource_id: null,
    source_folio_instance_id: null,
    instance_id: null,
    holdings_id: null,
    temporary_location: null,
    permanent_location: null,
    lock: { locked: false, kind: null, reason: null },
    capabilities: { edit: true, delete: true, move: true, reorder: true },
    authors: null,
    publisher: null,
    publicationYear: null,
    isbn: null,
    issn: null,
    doi: null,
    edition: null,
    oclcNumber: null,
    volume: null,
    issue: null,
    pages: null,
    url: null,
    displayStartDate: null,
    displayEndDate: null,
    instance_hrid: null,
    chapter_title: null,
    copy: null,
    temporary_location_id: null,
    permanent_location_id: null,
    ...overrides,
  };
}
