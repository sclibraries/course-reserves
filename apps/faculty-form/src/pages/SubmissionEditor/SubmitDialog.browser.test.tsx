import { act, useRef, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole } from '@testing-library/dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { page } from '@vitest/browser/context';
import { expectNoAxeViolations } from '@/test/browser';
import { Button } from '@/components/ui/button';
import SubmissionEditorContext, { type SubmissionEditorContextValue } from './SubmissionEditorContext';
import SubmitDialog from './SubmitDialog';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const expectReflow = async () => {
  for (const width of [320, 768, 1280]) {
    await page.viewport(width, 900);
    expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(window.innerWidth + 1);
  }
};

function DialogHarness({
  confirmSubmit,
}: {
  confirmSubmit: (makeReadOnly: () => void) => Promise<{ success: boolean; message?: string }>;
}) {
  const [open, setOpen] = useState(false);
  const [isReadOnly, setIsReadOnly] = useState(false);
  const submitButtonRef = useRef<HTMLButtonElement>(null);
  const context = {
    reserve: {
      id: 'reserve-synthetic', courseCode: 'TST 101', term: 'Fall 2026',
      items: [{ id: 'item-1' }], folders: [],
    },
    isEditingSubmission: true,
    isReadOnly,
    submissionHandlers: { confirmSubmit: () => confirmSubmit(() => setIsReadOnly(true)) },
    submitButtonRef,
  } as unknown as SubmissionEditorContextValue;

  return (
    <>
      <header>
        <Button type="button" variant="ghost" size="icon" aria-label="Back to dashboard">
          <span aria-hidden="true">←</span>
        </Button>
        <Button ref={submitButtonRef} type="button" disabled={isReadOnly} onClick={() => setOpen(true)}>
          Update Submission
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
    confirmSubmit: (makeReadOnly: () => void) => Promise<{ success: boolean; message?: string }>
  ) => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(<DialogHarness confirmSubmit={confirmSubmit} />));
    const opener = getByRole(document.body, 'button', { name: 'Update Submission' });
    opener.focus();
    await act(async () => fireEvent.click(opener));
    return opener;
  };

  it('has no axe violations or overflow while submission is pending', async () => {
    let finishSubmit!: (result: { success: boolean }) => void;
    const submit = new Promise<{ success: boolean }>((resolve) => { finishSubmit = resolve; });
    const confirmSubmit = vi.fn(async () => submit);
    await render(confirmSubmit);

    await act(async () => fireEvent.click(getByRole(document.body, 'button', { name: 'Save changes' })));

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'button', { name: 'Saving...' })).toBeTruthy();
    await expectReflow();
    await expectNoAxeViolations(dialog);

    await act(async () => { finishSubmit({ success: true }); await submit; });
  });

  it('has no axe violations or overflow after a locked save failure and returns focus to fallback', async () => {
    const confirmSubmit = vi.fn(async (makeReadOnly: () => void) => {
      makeReadOnly();
      return { success: false, message: 'This submission can no longer be edited' };
    });
    const opener = await render(confirmSubmit);

    await act(async () => {
      fireEvent.click(getByRole(document.body, 'button', { name: 'Save changes' }));
      await Promise.resolve();
    });

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'heading', { name: 'Update Submission?' })).toBeTruthy();
    expect(getByRole(dialog, 'alert').textContent).toBe('This submission can no longer be edited');
    expect((opener as HTMLButtonElement).disabled).toBe(true);
    await expectReflow();
    await expectNoAxeViolations(dialog);

    act(() => fireEvent.click(getByRole(dialog, 'button', { name: 'Cancel' })));
    await vi.waitFor(() => {
      expect(document.activeElement).toBe(getByRole(document.body, 'button', { name: 'Back to dashboard' }));
    });
  });
});
