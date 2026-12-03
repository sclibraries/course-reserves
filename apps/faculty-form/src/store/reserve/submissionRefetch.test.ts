import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { isSubmissionReadOnly } from '@/hooks/useSubmissionLock';
import type { FacultyItemWire } from './facultyItemMapping';
import type { CourseReserve } from './types';
import type { BackendSubmission } from './submissionMapping';
import { mapSubmissionDetailItem, mapSubmissionIndexItem } from './submissionMapping';
import { adoptSubmittedServerReserve } from './submittedEditSession';

type RefetchOptions = {
  previousServerReserve?: CourseReserve;
  onRemoteItemsChanged?: (changed: boolean) => void;
};

let store: typeof import('../useReserveStore').useReserveStore;

describe('submission refocus refresh', () => {
  beforeEach(async () => {
    vi.stubGlobal('localStorage', makeLocalStorageMock());
    vi.resetModules();
    store = (await import('../useReserveStore')).useReserveStore;
  });

  afterEach(() => vi.unstubAllGlobals());

  it('keeps a dirty submitted copy during a detail refresh and reports remote changes', async () => {
    const serverBeforeEdit = mapSubmissionDetailItem(backendSubmission({
      unfoldered_items: [backendMaterial(22, 'Previous server title')],
    }));
    const tracked = adoptSubmittedServerReserve(serverBeforeEdit);
    const local: CourseReserve = {
      ...tracked,
      courseTitle: 'Local course title',
      items: tracked.items.map((item) => ({ ...item, title: 'Unsaved local title' })),
    };
    store.setState({ reserves: [local] });
    const onRemoteItemsChanged = vi.fn();
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      status: 'complete', is_locked: true, can_edit: false, locked_by_staff_id: 17,
      unfoldered_items: [backendMaterial(22, 'Server title')],
    })));

    const fetchWithRefetchOptions = store.getState().fetchSubmissionDetails as unknown as (
      id: string, silent: boolean, options: RefetchOptions
    ) => Promise<CourseReserve | null>;
    const result = await fetchWithRefetchOptions('submission-1', true, {
      onRemoteItemsChanged,
    });

    expect(result?.items[0].title).toBe('Unsaved local title');
    expect(result?.courseTitle).toBe('Local course title');
    expect(result?.submittedBaseline).toEqual(local.submittedBaseline);
    expect(result).toMatchObject({
      status: 'complete', isLocked: true, canEdit: false, lockedBy: '17',
    });
    expect(isSubmissionReadOnly(result)).toBe(true);
    expect(onRemoteItemsChanged).toHaveBeenCalledWith(true);
    expect(store.getState().getReserveById('submission-1')).toEqual(result);
  });

  it('adopts a clean submitted copy and its baseline during detail refresh', async () => {
    const local = adoptSubmittedServerReserve(mapSubmissionDetailItem(backendSubmission({
      unfoldered_items: [backendMaterial(22, 'Previous server title')],
    })));
    store.setState({ reserves: [local] });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      status: 'submitted', is_locked: false, can_edit: true,
      unfoldered_items: [backendMaterial(22, 'Server title')],
    })));

    await store.getState().fetchSubmissionDetails('submission-1', true);

    const refreshed = store.getState().getReserveById('submission-1');
    expect(refreshed?.items.map((item) => item.title)).toEqual(['Server title']);
    expect(refreshed?.submittedBaseline?.items[0].title).toBe('Server title');
  });

  it('replaces an old submitted copy and adopts a server baseline', async () => {
    const oldCopy = {
      ...mapSubmissionDetailItem(backendSubmission({
        unfoldered_items: [backendMaterial(22, 'Old local title')],
      })),
      draftVersion: 2,
    };
    store.setState({ reserves: [oldCopy] });
    const onRemoteItemsChanged = vi.fn();
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      status: 'complete', is_locked: true, can_edit: false,
      draft_version: 4,
      unfoldered_items: [backendMaterial(22, 'New server title')],
    })));

    const fetchWithRefetchOptions = store.getState().fetchSubmissionDetails as unknown as (
      id: string, silent: boolean, options: RefetchOptions
    ) => Promise<CourseReserve | null>;
    const result = await fetchWithRefetchOptions('submission-1', true, { onRemoteItemsChanged });

    expect(result?.items[0].title).toBe('New server title');
    expect(result?.submittedBaseline?.items[0].title).toBe('New server title');
    expect(result).toMatchObject({
      status: 'complete', isLocked: true, canEdit: false, draftVersion: 4,
    });
    expect(onRemoteItemsChanged).toHaveBeenCalledWith(false);
  });

  it('keeps the existing refetch merge for server drafts', async () => {
    const previousServer = mapSubmissionDetailItem(backendSubmission({
      status: 'draft', unfoldered_items: [backendMaterial(22, 'Previous server title')],
    }));
    const local = mapSubmissionDetailItem(backendSubmission({
      status: 'draft', unfoldered_items: [backendMaterial(22, 'Previous server title')],
    }));
    local.items[0].title = 'Unsaved draft title';
    store.setState({ reserves: [local] });
    const onRemoteItemsChanged = vi.fn();
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      status: 'draft', unfoldered_items: [backendMaterial(22, 'New server title')],
    })));

    const fetchWithRefetchOptions = store.getState().fetchSubmissionDetails as unknown as (
      id: string, silent: boolean, options: RefetchOptions
    ) => Promise<CourseReserve | null>;
    const result = await fetchWithRefetchOptions('submission-1', true, {
      previousServerReserve: previousServer,
      onRemoteItemsChanged,
    });

    expect(result?.items[0].title).toBe('Unsaved draft title');
    expect(result?.status).toBe('draft');
    expect(onRemoteItemsChanged).toHaveBeenCalledWith(true);
  });

  it('keeps dirty submitted copies on an index refresh', async () => {
    const tracked = adoptSubmittedServerReserve(mapSubmissionIndexItem(backendSubmission({
      unfoldered_items: [backendMaterial(22, 'Previous server title')],
    })));
    const local: CourseReserve = {
      ...tracked,
      submissionNotes: 'Local note',
      items: tracked.items.map((item) => ({ ...item, title: 'Unsaved local title' })),
    };
    store.setState({ reserves: [local] });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      status: 'complete', can_edit: false,
      unfoldered_items: [backendMaterial(22, 'Server title')],
    })));

    await store.getState().fetchSubmissions(true);

    const refreshed = store.getState().getReserveById('submission-1');
    expect(refreshed?.items[0].title).toBe('Unsaved local title');
    expect(refreshed?.submissionNotes).toBe('Local note');
    expect(refreshed?.submittedBaseline).toEqual(local.submittedBaseline);
    expect(refreshed).toMatchObject({ status: 'complete', canEdit: false });
  });

  it('adopts clean submitted copies and baselines on an index refresh', async () => {
    const local = adoptSubmittedServerReserve(mapSubmissionIndexItem(backendSubmission({
      unfoldered_items: [backendMaterial(22, 'Previous server title')],
    })));
    store.setState({ reserves: [local] });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(backendResponse({
      course_title: 'Updated course title',
      unfoldered_items: [backendMaterial(22, 'Server title')],
    })));

    await store.getState().fetchSubmissions(true);

    const refreshed = store.getState().getReserveById('submission-1');
    expect(refreshed?.courseTitle).toBe('Updated course title');
    expect(refreshed?.items[0].title).toBe('Server title');
    expect(refreshed?.submittedBaseline?.courseTitle).toBe('Updated course title');
    expect(refreshed?.submittedBaseline?.items[0].title).toBe('Server title');
  });

  it.each(['details-present', 'details-omitted', 'index'] as const)(
    'keeps an acknowledged reserve across a stale %s read and applies a later one',
    async (readKind) => {
      const isDetailsRead = readKind !== 'index';
      const local = adoptSubmittedServerReserve(mapSubmissionDetailItem(backendSubmission({
        course_title: 'Before save',
        unfoldered_items: [backendMaterial(22, 'Before save')],
      })));
      store.setState({ reserves: isDetailsRead ? [local] : [] });
      const staleRead = deferred<Response>();
      const freshRead = deferred<Response>();
      const fetchMock = vi.fn();
      if (isDetailsRead) {
        fetchMock.mockReturnValueOnce(staleRead.promise).mockReturnValueOnce(freshRead.promise);
      } else {
        fetchMock
          .mockReturnValueOnce(staleRead.promise)
          .mockResolvedValueOnce(backendResponse({ course_title: 'Before save' }))
          .mockResolvedValueOnce(backendResponse({
            submission_uuid: 'submission-2', course_code: 'CHEM 102', course_title: 'Before second save',
            unfoldered_items: [backendMaterial(23, 'Before second save')],
          }))
          .mockReturnValueOnce(freshRead.promise);
      }
      vi.stubGlobal('fetch', fetchMock);
      const startRead = () => isDetailsRead
        ? store.getState().fetchSubmissionDetails('submission-1', true)
        : store.getState().fetchSubmissions(true).then(() => store.getState().getReserveById('submission-1'));

      const readStartedBeforeSave = startRead();
      await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
      if (readKind === 'index') {
        await store.getState().fetchSubmissionDetails('submission-1', true);
        await store.getState().fetchSubmissionDetails('submission-2', true);
      }
      store.getState().adoptSavedSubmission('submission-1', backendSubmission({
        course_title: 'Acknowledged save',
        unfoldered_items: [backendMaterial(22, 'Acknowledged save')],
      }));
      if (readKind === 'index') {
        store.getState().adoptSavedSubmission('submission-2', backendSubmission({
          submission_uuid: 'submission-2',
          course_code: 'CHEM 102',
          course_title: 'Acknowledged second save',
          unfoldered_items: [backendMaterial(23, 'Acknowledged second save')],
        }));
      }
      staleRead.resolve(readKind === 'details-omitted'
        ? backendResponse({ submission_uuid: 'another-submission', course_title: 'Stale response' })
        : backendResponse({
          submission_uuid: 'submission-1',
          course_title: 'Stale response',
          unfoldered_items: [backendMaterial(22, 'Stale response')],
        }));
      const staleResult = await readStartedBeforeSave;

      expect(store.getState().getReserveById('submission-1')?.courseTitle).toBe('Acknowledged save');
      expect(staleResult?.courseTitle).toBe('Acknowledged save');
      if (readKind === 'index') {
        expect(store.getState().getReserveById('submission-2')?.courseTitle).toBe('Acknowledged second save');
      }

      const readStartedAfterSave = startRead();
      await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(isDetailsRead ? 2 : 4));
      freshRead.resolve(backendResponse({
        course_title: 'Later response',
        unfoldered_items: [backendMaterial(22, 'Later response')],
      }));
      await readStartedAfterSave;

      expect(store.getState().getReserveById('submission-1')?.courseTitle).toBe('Later response');
    },
  );

  it('does not fetch or replace local-only drafts', async () => {
    const localDraft = buildReserve({ id: 'reserve-local' });
    store.setState({ reserves: [localDraft] });
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);

    const result = await store.getState().fetchSubmissionDetails('reserve-local', true);

    expect(fetch).not.toHaveBeenCalled();
    expect(result).toEqual(localDraft);
    expect(store.getState().getReserveById('reserve-local')).toEqual(localDraft);
  });
});

function buildReserve(overrides: Partial<CourseReserve> = {}): CourseReserve {
  const reserve: CourseReserve = {
    id: 'submission-1', courseCode: 'BIO 101', courseTitle: 'Biology', section: '01',
    instructors: 'Faculty One', term: '2026FA', status: 'submitted',
    items: [
      { id: 'local-item-2', title: 'Unsaved second', materialType: 'article', status: 'draft', displayOrder: 1 },
      { id: 'local-item-1', title: 'Unsaved first', materialType: 'book', status: 'draft', displayOrder: 0 },
    ],
    folders: [
      { id: 'local-folder-b', title: 'Unsaved folder B', isOpen: false, itemIds: [] },
      { id: 'local-folder-a', title: 'Unsaved folder A', isOpen: true, itemIds: [] },
    ],
    layout: [],
    lastUpdated: 'Jun 17, 2026', isLocked: false, canEdit: true,
    ...overrides,
  };
  return {
    ...reserve,
    layout: overrides.layout || [
      ...reserve.folders.map((folder) => ({ kind: 'folder' as const, id: folder.id })),
      ...reserve.items.filter((item) => !item.folderId).map((item) => ({ kind: 'item' as const, id: item.id })),
    ],
  };
}

function backendMaterial(id: number, title: string): FacultyItemWire {
  return {
    kind: 'new', id, folder_id: null, folder_name: null, position: null, display_order: 0,
    is_reuse: false, title, journalTitle: null, material_type: 'book', status: 'draft',
    assignedPages: null, faculty_notes: null, barcode: null, call_number: null, eds: null,
    source_resource_id: null, source_folio_instance_id: null, instance_id: null, holdings_id: null,
    temporary_location: null, permanent_location: null,
    lock: { locked: false, kind: null, reason: null },
    capabilities: { edit: true, delete: true, move: true, reorder: true },
    authors: null, publisher: null, publicationYear: null, isbn: null, issn: null, doi: null,
    edition: null, oclcNumber: null, volume: null, issue: null, pages: null, url: null,
    displayStartDate: null, displayEndDate: null, instance_hrid: null, chapter_title: null, copy: null,
    temporary_location_id: null, permanent_location_id: null,
  };
}

function backendSubmission(overrides: Partial<BackendSubmission> = {}): BackendSubmission {
  return {
    submission_uuid: 'submission-1', course_code: 'BIO 101', course_title: 'Biology',
    section: '01', faculty_display_name: 'Faculty One', term_code: '2026FA',
    updated_at: '2026-06-18T12:00:00.000Z', status: 'submitted', can_edit: true,
    folders: [], unfoldered_items: [backendMaterial(22, 'Server title')],
    ...overrides,
  };
}

function backendResponse(overrides: Partial<BackendSubmission> = {}): Response {
  return {
    ok: true,
    json: async () => ({
      meta: { totalCount: 1 },
      items: [backendSubmission(overrides)],
    }),
  } as Response;
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((resolvePromise) => { resolve = resolvePromise; });
  return { promise, resolve };
}

function makeLocalStorageMock() {
  const values: Record<string, string> = {};
  return {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
    key: (index: number) => Object.keys(values)[index] ?? null,
    get length() { return Object.keys(values).length; },
  };
}
