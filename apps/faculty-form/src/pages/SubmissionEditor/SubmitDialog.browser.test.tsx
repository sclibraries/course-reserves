import { act, useRef, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole } from '@testing-library/dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';
import { Button } from '@/components/ui/button';
import SubmissionEditorContext, { type SubmissionEditorContextValue } from './SubmissionEditorContext';
import SubmitDialog from './SubmitDialog';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

function DialogHarness({
  isEditingSubmission,
  confirmSubmit,
}: {
  isEditingSubmission: boolean;
  confirmSubmit: (makeReadOnly: () => void) => Promise<{ success: boolean; message?: string }>;
}) {
  const [open, setOpen] = useState(false);
  const [isReadOnly, setIsReadOnly] = useState(false);
  const submitButtonRef = useRef<HTMLButtonElement>(null);
  const backButtonRef = useRef<HTMLButtonElement>(null);
  const context = {
    reserve: {
      id: 'reserve-synthetic', courseCode: 'TST 101', term: 'Fall 2026',
      items: [{ id: 'item-1' }], folders: [],
    },
    isEditingSubmission,
    isReadOnly,
    submissionHandlers: { confirmSubmit: () => confirmSubmit(() => setIsReadOnly(true)) },
    submitButtonRef,
    backButtonRef,
  } as unknown as SubmissionEditorContextValue;

  return (
    <>
      <header>
        <Button ref={backButtonRef} type="button" variant="ghost" size="icon" aria-label="Back to dashboard">
          <span aria-hidden="true">←</span>
        </Button>
        <Button ref={submitButtonRef} type="button" disabled={isReadOnly} onClick={() => setOpen(true)}>
          {isEditingSubmission ? 'Update Submission' : 'Submit to Library'}
        </Button>
      </header>
      <SubmissionEditorContext.Provider value={context}>
        <SubmitDialog
          showSubmitDialog={open}
          setShowSubmitDialog={setOpen}
          emailConfirmation={false}
          setEmailConfirmation={() => {}}
        />
      </SubmissionEditorContext.Provider>
    </>
  );
}

describe('SubmitDialog in Chromium', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
  });

  const render = async (
    isEditingSubmission: boolean,
    confirmSubmit: (makeReadOnly: () => void) => Promise<{ success: boolean; message?: string }>
  ) => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(<DialogHarness isEditingSubmission={isEditingSubmission} confirmSubmit={confirmSubmit} />));
    const backButton = getByRole(document.body, 'button', { name: 'Back to dashboard' });
    const opener = getByRole(document.body, 'button', {
      name: isEditingSubmission ? 'Update Submission' : 'Submit to Library',
    });
    opener.focus();
    await act(async () => fireEvent.click(opener));
    return { opener, backButton };
  };

  it.each([
    { mode: 'create', isEditingSubmission: false, action: 'Submit', pending: 'Submitting...' },
    { mode: 'existing request', isEditingSubmission: true, action: 'Save changes', pending: 'Saving...' },
  ])('checks $mode pending state, reflow, and axe', async ({ mode, isEditingSubmission, action, pending }) => {
    let finishSubmit!: (result: { success: boolean }) => void;
    const submit = new Promise<{ success: boolean }>((resolve) => { finishSubmit = resolve; });
    const confirmSubmit = vi.fn(async () => submit);
    await render(isEditingSubmission, confirmSubmit);

    await act(async () => fireEvent.click(getByRole(document.body, 'button', { name: action })));

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'button', { name: pending })).toBeTruthy();
    if (!isEditingSubmission) {
      expect(getByRole(dialog, 'checkbox', { name: 'Email me a confirmation' })).toBeTruthy();
    }
    await expectNoHorizontalOverflow([320, 768, 1280]);
    await expectNoAxeViolations(dialog);

    await act(async () => { finishSubmit({ success: true }); await submit; });
  });

  it.each([
    {
      mode: 'create', isEditingSubmission: false, becomesReadOnly: false,
      message: "Couldn't submit this reserve request",
    },
    {
      mode: 'existing request', isEditingSubmission: true, becomesReadOnly: true,
      message: 'This submission can no longer be edited',
    },
  ])('checks $mode failure, reflow, axe, and focus restoration', async ({ isEditingSubmission, becomesReadOnly, message }) => {
    const confirmSubmit = vi.fn(async (makeReadOnly: () => void) => {
      if (becomesReadOnly) makeReadOnly();
      return { success: false, message };
    });
    const { opener, backButton } = await render(isEditingSubmission, confirmSubmit);

    await act(async () => {
      fireEvent.click(getByRole(document.body, 'button', {
        name: isEditingSubmission ? 'Save changes' : 'Submit',
      }));
      await Promise.resolve();
    });

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'alert').textContent).toBe(message);
    if (!isEditingSubmission) {
      expect(getByRole(dialog, 'checkbox', { name: 'Email me a confirmation' })).toBeTruthy();
    } else {
      expect(getByRole(dialog, 'heading', { name: 'Update Submission?' })).toBeTruthy();
      expect((opener as HTMLButtonElement).disabled).toBe(true);
    }
    await expectNoHorizontalOverflow([320, 768, 1280]);
    await expectNoAxeViolations(dialog);

    await act(async () => fireEvent.click(getByRole(dialog, 'button', { name: 'Cancel' })));
    const focusTarget = becomesReadOnly ? backButton : opener;
    await vi.waitFor(() => expect(document.activeElement).toBe(focusTarget));
  });
});
