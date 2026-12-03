import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { getAllByRole, getByRole, waitFor } from '@testing-library/dom';
import { Toaster, toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useDraftLogout } from './useDraftLogout';
import { notify } from '@/services/notify';
import { useDraftStore } from '@/store/draftStore';
import { useReserveStore } from '@/store/useReserveStore';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import type { CourseReserve } from '@/store/reserve/types';

const api = vi.hoisted(() => ({ syncDraft: vi.fn() }));
vi.mock('@/services/api/facultyDraftApi', () => api);
vi.mock('@/handlers/submissionPayload', () => ({ buildSubmissionPayload: vi.fn(() => ({})) }));
vi.mock('@/services/notify', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/notify')>();
  return {
    ...actual,
    notify: {
      success: vi.fn(actual.notify.success),
      error: vi.fn(actual.notify.error),
      info: vi.fn(actual.notify.info),
    },
  };
});

vi.hoisted(() => {
  const values: Record<string, string> = {};
  // @ts-expect-error - vi is available while evaluating the hoisted setup
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
  });
});

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

function Harness({ onLogout }: { onLogout: () => void }) {
  const { handleSaveAndLogout } = useDraftLogout(onLogout);
  return <><button onClick={() => void handleSaveAndLogout()}>Save and log out</button><Toaster /></>;
}

function submittedReserve(id: string, title: string): CourseReserve {
  return adoptSubmittedServerReserve({
    id,
    submissionUuid: id,
    courseCode: 'BIO 101',
    courseTitle: title,
    section: '01',
    instructors: 'Synthetic Faculty',
    term: '2026FA',
    status: 'submitted',
    items: [{
      id: `${id}-item`, backendItemId: '1', backendKind: 'new', title,
      materialType: 'book', status: 'pending',
    }],
    folders: [],
    layout: [{ kind: 'item', id: `${id}-item` }],
    lastUpdated: 'Dec 1, 2026',
  });
}

describe('useDraftLogout', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  beforeEach(() => {
    vi.clearAllMocks();
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [] });
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
  });

  afterEach(() => {
    act(() => toast.dismiss());
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
  });

  it('announces saved drafts before logging out', async () => {
    const onLogout = vi.fn();
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
    });

    expect(notify.success).toHaveBeenCalledWith('All changes saved');
    expect(onLogout).toHaveBeenCalledOnce();
  });

  it('keeps the user signed in and reports a generic save error with its reference', async () => {
    const onLogout = vi.fn();
    useReserveStore.setState({ reserves: [{
      id: 'reserve-1', courseCode: 'BIO 101', courseTitle: 'Synthetic Biology', section: '01',
      instructors: 'Test Faculty', term: 'Fall 2026', status: 'draft', items: [], folders: [], layout: [], lastUpdated: '2026-10-20',
    }] as never });
    useDraftStore.getState().markAsChanged('reserve-1');
    api.syncDraft.mockRejectedValue({ response: { data: { message: 'database password leaked', reference_id: '7F3K2Q' } } });
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
    });

    expect(notify.error).toHaveBeenCalledWith("Couldn't save your drafts", { reference: '7F3K2Q' });
    expect(onLogout).not.toHaveBeenCalled();
  });

  it('keeps submitted changes out of draft syncs and reports draft failures with pending courses', async () => {
    const onLogout = vi.fn();
    const draft = {
      id: 'reserve-draft', courseCode: 'BIO 102', courseTitle: 'Draft Biology', section: '01',
      instructors: 'Synthetic Faculty', term: '2026FA', status: 'draft', items: [], folders: [], layout: [], lastUpdated: 'Dec 1, 2026',
    };
    const dirtyBase = submittedReserve('submission-dirty', 'Dirty Biology');
    const linkedDraft = {
      ...draft,
      id: 'reserve-browser',
      submissionUuid: dirtyBase.id,
      courseCode: dirtyBase.courseCode,
      courseTitle: dirtyBase.courseTitle,
    };
    const cleanSubmitted = submittedReserve('submission-clean', 'Clean Biology');
    const dirtySubmitted = {
      ...dirtyBase,
      items: dirtyBase.items.map((item) => ({ ...item, title: 'Unsaved Biology' })),
    };
    useReserveStore.setState({ reserves: [draft, linkedDraft, cleanSubmitted, dirtySubmitted] as never });
    const draftStore = useDraftStore.getState();
    draftStore.markAsChanged('reserve-draft');
    draftStore.markAsChanged('reserve-browser');
    draftStore.markAsChanged('submission-clean');
    api.syncDraft.mockRejectedValue({ response: { data: { message: 'Synthetic draft detail', reference_id: 'DRF7K2' } } });
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
      await waitFor(() => expect(notify.error).toHaveBeenCalledOnce());
    });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(api.syncDraft.mock.calls[0][0].id).toBe('reserve-draft');
    expect(useDraftStore.getState().hasUnsavedChanges['reserve-draft']).toBe(true);
    expect(useDraftStore.getState().hasUnsavedChanges['reserve-browser']).toBe(true);
    expect(useDraftStore.getState().hasUnsavedChanges['submission-clean']).toBe(false);
    expect(useDraftStore.getState().hasChanges('submission-dirty')).toBe(false);
    expect(notify.success).not.toHaveBeenCalled();
    expect(onLogout).not.toHaveBeenCalled();
    const expectedMessage = "Couldn't save your drafts Unsaved submitted changes for BIO 101 — Dirty Biology. Open it and save your changes, or undo them, before signing out.";
    expect(notify.error).toHaveBeenCalledWith(expectedMessage, { reference: 'DRF7K2' });
    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.querySelector('[data-title]')?.textContent).toBe(expectedMessage);
    expect(toastNode.textContent).toContain('Reference: DRF7K2');
    expect(getAllByRole(document.body, 'listitem')).toHaveLength(1);
  });
});
