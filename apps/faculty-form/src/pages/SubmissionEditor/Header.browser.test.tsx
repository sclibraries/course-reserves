import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import Header from './Header';
import SubmissionEditorContext, { type SubmissionEditorContextValue } from './SubmissionEditorContext';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';

const headerMocks = vi.hoisted(() => ({ notifyInfo: vi.fn() }));

vi.mock('@/services/notify', () => ({
  getSafeErrorFeedback: vi.fn(),
  notify: { info: headerMocks.notifyInfo, success: vi.fn(), error: vi.fn() },
}));

const context = {
  reserve: { courseCode: 'TEST 101', term: 'Fall 2026' },
  id: 'test-reserve-101',
  isEditingSubmission: false,
  hasPreviousOffering: true,
  isReadOnly: false,
  saveDraft: async () => true,
  ensureServerUuid: async () => 'server-draft-1',
  isSaving: false,
  hasUnsavedChanges: false,
  lastSaveTime: null,
  saveError: null,
  submissionHandlers: { handleSubmit: vi.fn() },
} as unknown as SubmissionEditorContextValue;

describe('SubmissionEditor Header in Chromium', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
  });

  beforeEach(() => {
    Object.assign(context, {
      isEditingSubmission: false,
      isReadOnly: false,
      hasUnsavedChanges: false,
      submittedEditNotice: false,
      submittedEditLoadError: false,
      submissionHandlers: { handleSubmit: vi.fn() },
    });
    headerMocks.notifyInfo.mockReset();
  });

  const renderHeader = async () => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(
      <MemoryRouter>
        <SubmissionEditorContext.Provider value={context}>
          <Header />
        </SubmissionEditorContext.Provider>
      </MemoryRouter>,
    ));
    if (!context.isEditingSubmission) expect(container.textContent).toContain('Reuse last time’s list');
  };

  it('reflows the editor header at supported widths', async () => {
    await renderHeader();
    await expectNoHorizontalOverflow();
  });

  it('has no page overflow at tablet and desktop widths', async () => {
    await renderHeader();
    await expectNoHorizontalOverflow([768, 1280]);
  });

  it('shows submitted dirty state without a Save Draft action', async () => {
    Object.assign(context, { isEditingSubmission: true, hasUnsavedChanges: true });
    await renderHeader();

    expect(Array.from(container!.querySelectorAll('button')).some((button) => button.textContent === 'Save Draft'))
      .toBe(false);
    const dirtyStatus = container!.querySelector('[role="status"]');
    expect(dirtyStatus?.textContent).toBe('Unsaved changes');
    await expectNoAxeViolations(dirtyStatus!);
  });

  it('reports a no-op update without opening the submit dialog', async () => {
    const handleSubmit = vi.fn();
    Object.assign(context, {
      isEditingSubmission: true,
      hasUnsavedChanges: false,
      submissionHandlers: { handleSubmit },
    });
    await renderHeader();

    const updateButton = Array.from(container!.querySelectorAll('button'))
      .find((button) => button.textContent === 'Update Submission');
    await act(async () => updateButton?.click());

    expect(headerMocks.notifyInfo).toHaveBeenCalledWith('No changes to save');
    expect(handleSubmit).not.toHaveBeenCalled();
  });

  it('reflows and announces the old-copy notice', async () => {
    Object.assign(context, { isEditingSubmission: true, submittedEditNotice: true });
    await renderHeader();

    const notice = container!.querySelector('[data-testid="submitted-edit-notice"]');
    expect(notice?.textContent).toContain("Older unsaved changes from this browser weren't kept.");
    await expectNoHorizontalOverflow();
    await expectNoAxeViolations(notice!);
  });

  it('keeps the failed-load alert and Retry action accessible', async () => {
    Object.assign(context, { isEditingSubmission: true, isReadOnly: true, submittedEditLoadError: true });
    await renderHeader();

    const alert = container!.querySelector('[role="alert"]');
    expect(alert?.textContent).toContain('It remains read-only until it can be loaded.');
    expect(Array.from(alert!.querySelectorAll('button')).some((button) => button.textContent === 'Retry')).toBe(true);
    await expectNoHorizontalOverflow();
    await expectNoAxeViolations(alert!);
  });
});
