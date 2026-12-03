import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { getAllByRole, getByRole, waitFor } from '@testing-library/dom';
import { Toaster, toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useDraftLogout } from './useDraftLogout';
import { useHasAnyUnsavedChanges } from './useUnsavedChangesWarning';
import { notify } from '@/services/notify';
import { useDraftStore } from '@/store/draftStore';
import { useReserveStore } from '@/store/useReserveStore';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import type { CourseReserve } from '@/store/reserve/types';

const api = vi.hoisted(() => ({ syncDraft: vi.fn() }));
vi.mock('@/services/api/facultyDraftApi', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/services/api/facultyDraftApi')>(),
  syncDraft: api.syncDraft,
}));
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

function UnsavedChangesHarness() {
  return <output>{String(useHasAnyUnsavedChanges())}</output>;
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

  it.each([
    { label: 'succeeds', fails: false },
    { label: 'fails', fails: true },
  ])('keeps submitted changes out of draft syncs when a draft write $label', async ({ fails }) => {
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
    if (fails) {
      api.syncDraft.mockRejectedValue({ response: { data: { message: 'Synthetic draft detail', reference_id: 'DRF7K2' } } });
    } else {
      api.syncDraft.mockResolvedValue({ existing: false, submission_uuid: 'draft-server', draft_version: 1 });
    }
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
      await waitFor(() => expect(notify.error).toHaveBeenCalledOnce());
    });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(api.syncDraft.mock.calls[0][0].id).toBe('reserve-draft');
    expect(useDraftStore.getState().hasUnsavedChanges['reserve-draft']).toBe(fails);
    expect(useDraftStore.getState().hasUnsavedChanges['reserve-browser']).toBe(true);
    expect(useDraftStore.getState().hasUnsavedChanges['submission-clean']).toBe(false);
    expect(useDraftStore.getState().hasChanges('submission-dirty')).toBe(false);
    expect(notify.success).not.toHaveBeenCalled();
    expect(onLogout).not.toHaveBeenCalled();
    const expectedMessage = fails
      ? "Couldn't save your drafts. Unsaved submitted changes for BIO 101 — Dirty Biology. Open it and save your changes, or undo them, before signing out."
      : 'Unsaved submitted changes for BIO 101 — Dirty Biology. Open it and save your changes, or undo them, before signing out.';
    expect(notify.error).toHaveBeenCalledWith(expectedMessage, { reference: fails ? 'DRF7K2' : undefined });
    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.querySelector('[data-title]')?.textContent).toBe(expectedMessage);
    if (fails) {
      expect(toastNode.textContent).toContain('Reference: DRF7K2');
    } else {
      expect(toastNode.textContent).not.toContain('Reference:');
    }
    expect(getAllByRole(document.body, 'listitem')).toHaveLength(1);
  });

  it('rechecks submitted UUIDs and edits after a pending draft write', async () => {
    const onLogout = vi.fn();
    const draftA = {
      id: 'reserve-draft-a', courseCode: 'BIO 102', courseTitle: 'Draft Biology', section: '01',
      instructors: 'Synthetic Faculty', term: '2026FA', status: 'draft', items: [], folders: [], layout: [], lastUpdated: 'Dec 1, 2026',
    };
    const draftB = {
      ...draftA,
      id: 'reserve-browser-b',
      submissionUuid: 'submission-second',
    };
    const cleanSubmitted = submittedReserve('submission-clean', 'Clean Biology');
    useReserveStore.setState({ reserves: [draftA, draftB, cleanSubmitted] as never });
    useDraftStore.getState().markAsChanged('reserve-draft-a');
    useDraftStore.getState().markAsChanged('reserve-browser-b');
    let resolveDraftWrite!: (result: { existing: false; submission_uuid: string; draft_version: number }) => void;
    const draftWrite = new Promise<{ existing: false; submission_uuid: string; draft_version: number }>((resolve) => {
      resolveDraftWrite = resolve;
    });
    api.syncDraft.mockReturnValueOnce(draftWrite);
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
      await waitFor(() => expect(api.syncDraft).toHaveBeenCalledOnce());
    });

    const dirtySubmitted = {
      ...cleanSubmitted,
      items: cleanSubmitted.items.map((item) => ({ ...item, title: 'Unsaved Biology' })),
    };
    const submittedForDraftB = submittedReserve('submission-second', 'Second Biology');
    act(() => useReserveStore.setState((state) => ({
      reserves: state.reserves
        .map((reserve) => reserve.id === cleanSubmitted.id ? dirtySubmitted : reserve)
        .concat(submittedForDraftB),
    })));

    await act(async () => {
      resolveDraftWrite({ existing: false, submission_uuid: 'submission-new-draft', draft_version: 1 });
      await waitFor(() => expect(notify.error).toHaveBeenCalledOnce());
    });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(api.syncDraft.mock.calls[0][0].id).toBe('reserve-draft-a');
    expect(useDraftStore.getState().hasUnsavedChanges['reserve-browser-b']).toBe(false);
    expect(notify.error).toHaveBeenCalledWith(
      'Unsaved submitted changes for BIO 101 — Clean Biology. Open it and save your changes, or undo them, before signing out.',
      { reference: undefined },
    );
    expect(notify.success).not.toHaveBeenCalled();
    expect(onLogout).not.toHaveBeenCalled();
  });

  it('keeps a later draft failure reference when earlier failures have none', async () => {
    const onLogout = vi.fn();
    const drafts = ['reserve-first', 'reserve-second'].map((id) => ({
      id, courseCode: 'BIO 102', courseTitle: 'Draft Biology', section: '01',
      instructors: 'Synthetic Faculty', term: '2026FA', status: 'draft', items: [], folders: [], layout: [], lastUpdated: 'Dec 1, 2026',
    }));
    useReserveStore.setState({ reserves: drafts as never });
    useDraftStore.getState().markAsChanged('reserve-first');
    useDraftStore.getState().markAsChanged('reserve-second');
    api.syncDraft
      .mockRejectedValueOnce(new Error('First synthetic failure'))
      .mockRejectedValueOnce({ response: { data: { message: 'Second synthetic failure', reference_id: 'SYN-42' } } });
    act(() => root?.render(<Harness onLogout={onLogout} />));

    await act(async () => {
      container?.querySelector('button')?.click();
      await waitFor(() => expect(notify.error).toHaveBeenCalledOnce());
    });

    expect(api.syncDraft).toHaveBeenCalledTimes(2);
    expect(notify.error).toHaveBeenCalledWith("Couldn't save your drafts", { reference: 'SYN-42' });
    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.querySelector('[data-title]')?.textContent).toBe("Couldn't save your drafts");
    expect(toastNode.textContent).toContain('Reference: SYN-42');
    expect(onLogout).not.toHaveBeenCalled();
  });

  it('warns about dirty submitted edits with no draft flags', () => {
    const submitted = submittedReserve('submission-warning', 'Warning Biology');
    const dirtySubmitted = {
      ...submitted,
      items: submitted.items.map((item) => ({ ...item, title: 'Unsaved Biology' })),
    };
    useReserveStore.setState({ reserves: [dirtySubmitted] });
    expect(Object.values(useDraftStore.getState().hasUnsavedChanges).some(Boolean)).toBe(false);

    act(() => root?.render(<UnsavedChangesHarness />));

    expect(container?.textContent).toBe('true');
  });
});
