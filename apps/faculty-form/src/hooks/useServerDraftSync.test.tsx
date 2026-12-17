import React from 'react';
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CourseReserve } from '@/store/courseReservesStore';

const api = vi.hoisted(() => ({
  syncDraft: vi.fn(),
  getDraft: vi.fn(),
  submitDraft: vi.fn(),
}));
const toast = vi.hoisted(() => ({ error: vi.fn() }));

vi.mock('@/services/api/facultyDraftApi', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/services/api/facultyDraftApi')>(),
  syncDraft: api.syncDraft,
  getDraft: api.getDraft,
  submitDraft: api.submitDraft,
}));

vi.mock('@/services/notify', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/notify')>();
  return { ...actual, notify: { ...actual.notify, error: toast.error } };
});

vi.hoisted(() => {
  const values: Record<string, string> = {};
  // @ts-expect-error - vitest exposes vi while evaluating hoisted mocks
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
    key: (index: number) => Object.keys(values)[index] ?? null,
    get length() { return Object.keys(values).length; },
  });
});

import { useServerDraftSync } from './useServerDraftSync';
import { DraftConflictNotice } from '@/components/SubmissionEditor/DraftConflictNotice';
import { useReserveStore } from '@/store/useReserveStore';
import { useDraftStore } from '@/store/draftStore';
import { SUBMITTED_SAVE_CONTENTION_MESSAGE } from '@/services/submittedOperationErrors';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const initialReserve: CourseReserve = {
  id: 'reserve-local',
  courseCode: 'BIO 101',
  courseTitle: 'Synthetic Biology',
  section: '01',
  instructors: 'Test Faculty',
  term: '2027SP',
  status: 'draft',
  items: [],
  folders: [],
  layout: [],
  lastUpdated: 'Oct 20, 2026',
  courseAssignmentId: 'BIO-101-01-202702',
  academicPeriod: 'AP_202702',
};

function Harness({
  onReady,
  autoSaveEnabled = true,
}: {
  onReady: (sync: ReturnType<typeof useServerDraftSync>) => void;
  autoSaveEnabled?: boolean;
}) {
  const reserve = useReserveStore((state) => state.reserves.find((item) => item.id === initialReserve.id));
  const sync = useServerDraftSync(initialReserve.id, reserve, { autoSaveDelay: 3000, autoSaveEnabled });
  React.useEffect(() => onReady(sync), [onReady, sync]);

  return (
    <div>
      <span data-testid="save-status">{sync.saveStatus}</span>
      <div data-testid="items">{reserve?.items.map((item) => item.title).join(',')}</div>
      {sync.saveError && <p>{sync.saveError}</p>}
      <DraftConflictNotice visible={sync.hasConflict} onLoadLatest={sync.loadLatestVersion} />
    </div>
  );
}

describe('useServerDraftSync', () => {
  let container: HTMLDivElement;
  let root: Root;
  let sync: ReturnType<typeof useServerDraftSync> | null;

  beforeEach(() => {
    vi.useFakeTimers();
    vi.resetAllMocks();
    sync = null;
    useDraftStore.getState().clearAllDrafts();
    useReserveStore.setState({ reserves: [{ ...initialReserve }] });
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root.render(<Harness onReady={(value) => { sync = value; }} />));
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
    useReserveStore.setState({ reserves: [] });
    useDraftStore.getState().clearAllDrafts();
    vi.useRealTimers();
  });

  it('cancels a queued save when autosave becomes disabled', async () => {
    act(() => sync?.markChanged());
    act(() => root.render(<Harness autoSaveEnabled={false} onReady={(value) => { sync = value; }} />));
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(api.syncDraft).not.toHaveBeenCalled();
  });

  it('saves a new local draft before returning its server UUID', async () => {
    api.syncDraft.mockResolvedValue({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });
    let uuid: string | undefined;

    await act(async () => { uuid = await sync?.ensureServerUuid(); });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(api.syncDraft.mock.calls[0][0]).toMatchObject({ id: 'reserve-local' });
    expect(uuid).toBe('server-draft-1');
    expect(useReserveStore.getState().getReserveById(initialReserve.id)?.submissionUuid).toBe('server-draft-1');
  });

  it('creates once on the first change and saves later changes with the returned version', async () => {
    api.syncDraft
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 })
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 2 });

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(useReserveStore.getState().getReserveById(initialReserve.id)).toMatchObject({
      submissionUuid: 'server-draft-1', draftVersion: 1,
    });

    act(() => {
      useReserveStore.getState().updateReserve(initialReserve.id, {
        items: [{ id: 'item-1', title: 'Updated item', materialType: 'book', status: 'draft' }],
      });
      sync?.markChanged();
    });
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(api.syncDraft).toHaveBeenCalledTimes(2);
    expect(api.syncDraft.mock.calls[1][0]).toMatchObject({
      submissionUuid: 'server-draft-1', draftVersion: 1,
    });
    expect(api.syncDraft.mock.calls[1][1]).toMatchObject({ items: expect.any(Array) });
    expect(useReserveStore.getState().getReserveById(initialReserve.id)?.draftVersion).toBe(2);
  });

  it('shows Saved only after confirmation and retries failures with generic copy', async () => {
    let confirmCreate: ((value: { submission_uuid: string; status: 'draft'; draft_version: number }) => void) | undefined;
    api.syncDraft.mockImplementationOnce(() => new Promise((resolve) => { confirmCreate = resolve; }));
    api.syncDraft.mockRejectedValueOnce(new Error('synthetic network detail'));
    api.syncDraft.mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 2 });

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(container.querySelector('[data-testid="save-status"]')?.textContent).toBe('saving');

    await act(async () => {
      confirmCreate?.({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });
      await Promise.resolve();
    });
    expect(container.querySelector('[data-testid="save-status"]')?.textContent).toBe('saved');

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(container.textContent).toContain('Not saved - retrying');
    expect(container.textContent).not.toContain('synthetic network detail');

    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(container.querySelector('[data-testid="save-status"]')?.textContent).toBe('saved');
    expect(api.syncDraft).toHaveBeenCalledTimes(3);
  });

  it('stops retrying a rejected save until another edit and shows generic guidance', async () => {
    api.syncDraft
      .mockRejectedValueOnce({ response: { status: 400, data: { message: 'invalid item URL' } } })
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(sync?.saveStatus).toBe('error');
    expect(container.textContent).toContain('Not saved. Please contact the library if this continues.');
    expect(container.textContent).not.toContain('invalid item URL');
    await act(async () => { await vi.advanceTimersByTimeAsync(60000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(1);

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(2);
    expect(sync?.saveStatus).toBe('saved');
  });

  it('shows folder conflict guidance without retrying and saves again after the next edit', async () => {
    api.syncDraft
      .mockRejectedValueOnce({ response: { status: 422, data: { error_code: 'folder_name_taken', folder_name: 'Week 1' } } })
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });

    act(() => {
      useReserveStore.getState().updateReserve(initialReserve.id, {
        items: [{ id: 'item-1', title: 'Local edit', materialType: 'book', status: 'draft' }],
      });
      sync?.markChanged();
    });
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(sync?.saveStatus).toBe('error');
    expect(container.textContent).toContain('Two folders are named "Week 1". Rename one to save.');
    expect(container.querySelector('[data-testid="items"]')?.textContent).toContain('Local edit');
    await act(async () => { await vi.advanceTimersByTimeAsync(60000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(1);

    act(() => {
      useReserveStore.getState().updateReserve(initialReserve.id, {
        items: [{ id: 'item-1', title: 'Next local edit', materialType: 'book', status: 'draft' }],
      });
      sync?.markChanged();
    });
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(api.syncDraft).toHaveBeenCalledTimes(2);
    expect(sync?.saveStatus).toBe('saved');
  });

  it('retries save contention three times, preserves the draft, and resets after edits and manual saves', async () => {
    const serverDraft = {
      ...initialReserve,
      submissionUuid: 'server-draft-1',
      draftVersion: 7,
      items: [{ id: 'item-1', title: 'Local edit', materialType: 'book' as const, status: 'draft' as const }],
    };
    act(() => useReserveStore.setState({ reserves: [serverDraft] }));
    const contention = {
      response: { status: 409, data: { error_code: 'save_contention', reference: 'CNT-409' } },
    };
    api.syncDraft
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockRejectedValueOnce(contention)
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 8 });

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    await act(async () => { await vi.advanceTimersByTimeAsync(6000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(3);
    expect(toast.error).not.toHaveBeenCalled();

    await act(async () => { await vi.advanceTimersByTimeAsync(12000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(4);
    expect(sync?.saveStatus).toBe('error');
    expect(useDraftStore.getState().hasChanges(initialReserve.id)).toBe(true);
    expect(useReserveStore.getState().getReserveById(initialReserve.id)).toMatchObject({
      submissionUuid: 'server-draft-1', draftVersion: 7,
    });
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(toast.error).toHaveBeenCalledWith(
      SUBMITTED_SAVE_CONTENTION_MESSAGE,
      { reference: 'CNT-409' },
    );

    await act(async () => { await vi.advanceTimersByTimeAsync(60000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(4);

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(5);
    await act(async () => { await sync?.saveDraft(); });
    expect(api.syncDraft).toHaveBeenCalledTimes(6);
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(7);
    await act(async () => { await vi.advanceTimersByTimeAsync(6000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(8);
    await act(async () => { await vi.advanceTimersByTimeAsync(12000); });

    expect(api.syncDraft).toHaveBeenCalledTimes(9);
    expect(sync?.saveStatus).toBe('saved');
    expect(useDraftStore.getState().hasChanges(initialReserve.id)).toBe(false);
    expect(toast.error).toHaveBeenCalledTimes(1);
  });

  it('retries a server error', async () => {
    api.syncDraft
      .mockRejectedValueOnce({ response: { status: 500 } })
      .mockResolvedValueOnce({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(1);

    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(2);
    expect(sync?.saveStatus).toBe('saved');
  });

  it('keeps local edits on a conflict until the user loads the latest version', async () => {
    const serverDraft: CourseReserve = {
      ...initialReserve,
      id: 'server-draft-1',
      submissionUuid: 'server-draft-1',
      draftVersion: 3,
      items: [{ id: 'server-item', title: 'Server version', materialType: 'book', status: 'draft' }],
    };
    act(() => useReserveStore.setState({ reserves: [{
        ...initialReserve,
        submissionUuid: 'server-draft-1',
        draftVersion: 2,
        items: [{ id: 'local-item', title: 'Local edit', materialType: 'book', status: 'draft' }],
      }] }));
    api.syncDraft.mockRejectedValue({ response: { data: { error_code: 'draft_conflict', draft_version: 3 } } });
    api.getDraft.mockResolvedValue(serverDraft);
    act(() => root.render(<Harness onReady={(value) => { sync = value; }} />));

    act(() => sync?.markChanged());
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); });

    expect(sync?.saveStatus).toBe('conflict');
    await act(async () => { await vi.advanceTimersByTimeAsync(60000); });
    expect(api.syncDraft).toHaveBeenCalledTimes(1);
    expect(container.textContent).toContain('This list was changed on another device');
    expect(container.querySelector('[data-testid="items"]')?.textContent).toContain('Local edit');

    await act(async () => {
      container.querySelector('button')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });

    expect(api.getDraft).toHaveBeenCalledWith('server-draft-1');
    expect(container.querySelector('[data-testid="items"]')?.textContent).toContain('Server version');
    expect(container.querySelector('[data-testid="items"]')?.textContent).not.toContain('Local edit');
  });

  it('flushes a pending save when the page is hidden', async () => {
    api.syncDraft.mockResolvedValue({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });
    act(() => sync?.markChanged());
    await act(async () => {
      window.dispatchEvent(new Event('pagehide'));
      await Promise.resolve();
    });

    expect(api.syncDraft).toHaveBeenCalledTimes(1);
  });

  it('waits for an in-flight first save before promoting that same draft', async () => {
    let confirmSave: ((value: { submission_uuid: string; status: 'draft'; draft_version: number }) => void) | undefined;
    api.syncDraft.mockImplementationOnce(() => new Promise((resolve) => { confirmSave = resolve; }));
    api.submitDraft.mockResolvedValue({ status: 'submitted' });

    act(() => sync?.markChanged());
    let submitPromise: Promise<string | null> | undefined;
    act(() => {
      void sync?.saveDraft();
      submitPromise = sync?.submitCurrentDraft(false);
    });
    expect(api.submitDraft).not.toHaveBeenCalled();

    await act(async () => {
      confirmSave?.({ submission_uuid: 'server-draft-1', status: 'draft', draft_version: 1 });
      await submitPromise;
    });

    expect(api.submitDraft).toHaveBeenCalledWith('server-draft-1');
    await expect(submitPromise).resolves.toBe('server-draft-1');
  });
});
