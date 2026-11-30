import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CourseReserve } from '@/store/courseReservesStore';
import type { FacultyItemWire } from '@/store/reserve/facultyItemMapping';

const testStorage = vi.hoisted(() => {
  const values: Record<string, string> = {};
  const localStorage = {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
    key: (index: number) => Object.keys(values)[index] ?? null,
    get length() { return Object.keys(values).length; },
  };
  vi.stubGlobal('localStorage', localStorage);
  return { localStorage };
});

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('react-router-dom', () => ({
  Navigate: () => null,
  useNavigate: () => vi.fn(),
  useLocation: () => ({ pathname: '/submission/submission-1/edit', search: '', state: null }),
  useParams: () => ({ id: 'submission-1' }),
}));
vi.mock('@/hooks/usePreviousCourseDetection', () => ({ usePreviousCourseDetection: () => ({ hasExactMatchCourses: false }) }));
vi.mock('@/hooks/useUnsavedChangesWarning', () => ({ useUnsavedChangesWarning: () => {} }));
vi.mock('@/hooks/useContentOrganization', () => ({
  useOrganizedContent: () => ({ ungroupedItems: [], folders: [], mixedContent: [] }),
  useFilteredContent: () => ({ ungroupedItems: [], folders: [], mixedContent: [] }),
}));
vi.mock('./Header', () => ({ default: () => null }));
vi.mock('./ActionBar', async () => {
  const { useSubmissionEditorContext } = await import('./SubmissionEditorContext');
  const ActionBarMock = () => {
    const editor = useSubmissionEditorContext();
    return <button onClick={() => editor.itemHandlers.handleSaveItem({
      title: 'Local edit', materialType: 'Book', author: '', citation: '', sourceLink: '',
      requestType: '', publicNote: '',
    })}>Add local edit</button>;
  };
  return {
    default: ActionBarMock,
  };
});
vi.mock('./ContentList', async () => {
  const { useSubmissionEditorContext } = await import('./SubmissionEditorContext');
  const ContentListMock = () => {
    const { reserve } = useSubmissionEditorContext();
    return <div>{reserve.items.map((item) => <span key={item.id}>{item.title}</span>)}</div>;
  };
  return {
    default: ContentListMock,
  };
});
vi.mock('./SubmitDialog', () => ({ default: () => null }));
vi.mock('@/components/ItemModal', () => ({ ItemModal: () => null }));
vi.mock('@/components/CourseModal', () => ({ CourseModal: () => null }));
vi.mock('@/components/Communications/CorrectionRequiredDialog', () => ({ default: () => null }));

import SubmissionEditor from './index';
import { useDraftStore } from '@/store/draftStore';
import { useReserveStore } from '@/store/useReserveStore';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';

describe('SubmissionEditor refetch after the draft autosave stub resolves', () => {
  let container: HTMLDivElement;
  let root: Root;
  let fetchResponse: Record<string, unknown>;

  beforeEach(() => {
    vi.useFakeTimers();
    localStorage.clear();
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [adoptSubmittedServerReserve(buildReserve({ submissionUuid: 'submission-1' }))] });
    fetchResponse = buildResponse({ title: 'Server copy after refocus' });
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => fetchResponse }) as Response));
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root!.render(<SubmissionEditor />));
  });

  afterEach(() => {
    act(() => root.unmount());
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [] });
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.stubGlobal('localStorage', testStorage.localStorage);
    container.remove();
    document.body.innerHTML = '';
  });

  it('keeps local edits after the stub autosave clears its draft-store flag', async () => {
    await addLocalEdit();
    expect(localItemTitles()).toContain('Local edit');
    await advancePastStubSave();
    expect(useDraftStore.getState().hasChanges('submission-1')).toBe(false);
    expect(localItemTitles()).toContain('Local edit');

    await refocus();

    expect(container.textContent).toContain('Local edit');
    expect(container.textContent).not.toContain('Server copy after refocus');
  });

  it('applies the server copy on refocus when there were no local edits', async () => {
    await refocus();

    expect(container.textContent).toContain('Server copy after refocus');
    expect(container.textContent).not.toContain('Original server title');
  });

  it('keeps edits visible and explains the lock after the stub autosave resolves', async () => {
    fetchResponse = buildResponse({ title: 'Locked server copy', locked: true });
    await addLocalEdit();
    expect(localItemTitles()).toContain('Local edit');
    await advancePastStubSave();
    expect(useDraftStore.getState().hasChanges('submission-1')).toBe(false);

    await refocus();

    expect(container.querySelector('fieldset')?.disabled).toBe(true);
    expect(container.textContent).toContain('Local edit');
    expect(container.textContent).toContain(
      'Your unsaved changes could not be saved because library staff are working on this submission.'
    );
  });

  async function addLocalEdit() {
    await act(async () => {
      const button = Array.from(container.querySelectorAll('button'))
        .find((candidate) => candidate.textContent === 'Add local edit');
      button?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });
  }

  function localItemTitles() {
    return useReserveStore.getState().getReserveById('submission-1')?.items.map((item) => item.title) ?? [];
  }

  async function advancePastStubSave() {
    await act(async () => {
      await vi.advanceTimersByTimeAsync(4000);
    });
  }

  async function refocus() {
    await act(async () => {
      window.dispatchEvent(new Event('focus'));
      await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
      await vi.waitFor(() => expect(useReserveStore.getState().getReserveById('submission-1')?.status)
        .toBe((fetchResponse.items as Array<{ status: string }>)[0].status));
    });
  }
});

function buildReserve(overrides: Partial<CourseReserve> = {}): CourseReserve {
  const reserve: CourseReserve = {
    id: 'submission-1', courseCode: 'BIO 101', courseTitle: 'Biology', section: '01',
    instructors: 'Faculty One', term: '2026FA', status: 'submitted',
    items: [{ id: 'material-new-1', backendItemId: '1', backendKind: 'new', title: 'Original server title', materialType: 'book', status: 'draft' }],
    folders: [], layout: [], lastUpdated: 'Jun 17, 2026', isLocked: false, canEdit: true,
    ...overrides,
  };
  return {
    ...reserve,
    layout: overrides.layout || reserve.items.filter((item) => !item.folderId)
      .map((item) => ({ kind: 'item' as const, id: item.id })),
  };
}

function buildResponse({ title, locked = false }: { title: string; locked?: boolean }) {
  return {
    meta: { totalCount: 1 },
    items: [{
      submission_uuid: 'submission-1', course_code: 'BIO 101', course_title: 'Biology',
      section: '01', faculty_display_name: 'Faculty One', term_code: '2026FA',
      updated_at: '2026-06-18T12:00:00.000Z', status: locked ? 'in-progress' : 'submitted',
      is_locked: locked, can_edit: !locked, locked_by_staff_id: locked ? 17 : null,
      folders: [],
      unfoldered_items: [facultyItem(title)],
    }],
  };
}

function facultyItem(title: string): FacultyItemWire {
  return {
    kind: 'new', id: 1, folder_id: null, folder_name: null, position: null, display_order: 0,
    is_reuse: false, status: 'draft', title, journalTitle: null, material_type: 'book',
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

