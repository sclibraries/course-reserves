import { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole, queryByRole } from '@testing-library/dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import SubmitDialog from './SubmitDialog';

const mocks = vi.hoisted(() => {
  const contextValue = {
    reserve: {
      courseCode: 'TST 101',
      term: 'Sandbox Term 2026',
      items: [{ id: 'item-1' }, { id: 'item-2' }],
      folders: [{ id: 'folder-1' }],
    },
    isEditingSubmission: false,
    isReadOnly: false,
    submitButtonRef: { current: null as HTMLButtonElement | null },
    backButtonRef: { current: null as HTMLButtonElement | null },
    submissionHandlers: { confirmSubmit: vi.fn() },
  };
  return {
    contextValue,
    setReadOnly: undefined as ((readOnly: boolean) => void) | undefined,
    contextModule: { useSubmissionEditorContext: () => contextValue },
  };
});

vi.mock('./SubmissionEditorContext', () => mocks.contextModule);

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

function DialogHarness({
  initiallyOpen,
  isEditingSubmission,
}: {
  initiallyOpen: boolean;
  isEditingSubmission: boolean;
}) {
  const [open, setOpen] = useState(initiallyOpen);
  const [readOnly, setReadOnly] = useState(false);
  mocks.contextValue.isEditingSubmission = isEditingSubmission;
  mocks.contextValue.isReadOnly = readOnly;
  mocks.setReadOnly = setReadOnly;
  return (
    <>
      <header>
        <Button
          ref={(node) => { mocks.contextValue.backButtonRef.current = node; }}
          type="button"
          variant="ghost"
          size="icon"
          aria-label="Back to dashboard"
        >
          <span aria-hidden="true">←</span>
        </Button>
        <Button
          ref={(node) => { mocks.contextValue.submitButtonRef.current = node; }}
          type="button"
          disabled={readOnly}
          onClick={() => setOpen(true)}
        >
          {isEditingSubmission ? 'Update Submission' : 'Submit to Library'}
        </Button>
      </header>
      <SubmitDialog
        showSubmitDialog={open}
        setShowSubmitDialog={setOpen}
        emailConfirmation={false}
        setEmailConfirmation={() => {}}
      />
    </>
  );
}

describe('SubmitDialog', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  beforeEach(() => {
    mocks.contextValue.isEditingSubmission = false;
    mocks.contextValue.isReadOnly = false;
    mocks.contextValue.submissionHandlers.confirmSubmit = vi.fn();
    mocks.contextValue.submitButtonRef.current = null;
    mocks.contextValue.backButtonRef.current = null;
    mocks.setReadOnly = undefined;
  });

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
    document.body.innerHTML = '';
    vi.restoreAllMocks();
  });

  const render = (isEditingSubmission: boolean, initiallyOpen = true) => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root!.render(<DialogHarness initiallyOpen={initiallyOpen} isEditingSubmission={isEditingSubmission} />));
  };

  const openDialog = (isEditingSubmission: boolean) => {
    const opener = getByRole(document.body, 'button', {
      name: isEditingSubmission ? 'Update Submission' : 'Submit to Library',
    });
    opener.focus();
    act(() => fireEvent.click(opener));
    return opener;
  };

  it('renders confirmation content without DOM nesting warnings', () => {
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});

    render(false);

    const domNestingWarnings = consoleError.mock.calls.filter((call) =>
      String(call[0]).includes('validateDOMNesting')
    );

    expect(domNestingWarnings).toEqual([]);
  });

  it.each([
    { mode: 'create', isEditingSubmission: false, action: 'Submit', pending: 'Submitting...' },
    { mode: 'existing request', isEditingSubmission: true, action: 'Save changes', pending: 'Saving...' },
  ])('disables the $mode action while pending and sends only one request', async ({ isEditingSubmission, action, pending }) => {
    let finishSubmit!: (result: { success: boolean; message?: string }) => void;
    const submit = new Promise<{ success: boolean; message?: string }>((resolve) => { finishSubmit = resolve; });
    const confirmSubmit = vi.fn(() => submit);
    mocks.contextValue.submissionHandlers.confirmSubmit = confirmSubmit;
    render(isEditingSubmission, false);
    openDialog(isEditingSubmission);

    act(() => fireEvent.click(getByRole(document.body, 'button', { name: action })));

    const pendingButton = getByRole(document.body, 'button', { name: pending }) as HTMLButtonElement;
    expect(pendingButton.disabled).toBe(true);
    act(() => fireEvent.click(pendingButton));
    expect(confirmSubmit).toHaveBeenCalledTimes(1);

    await act(async () => { finishSubmit({ success: true }); await submit; });
    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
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
  ])('announces a $mode failure and restores focus to the right control', async ({ isEditingSubmission, becomesReadOnly, message }) => {
    mocks.contextValue.submissionHandlers.confirmSubmit = vi.fn(async () => {
      if (becomesReadOnly) mocks.setReadOnly?.(true);
      return { success: false, message };
    });
    render(isEditingSubmission, false);
    const opener = openDialog(isEditingSubmission) as HTMLButtonElement;

    await act(async () => {
      fireEvent.click(getByRole(document.body, 'button', {
        name: isEditingSubmission ? 'Save changes' : 'Submit',
      }));
      await Promise.resolve();
    });

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'heading', {
      name: isEditingSubmission ? 'Update Submission?' : 'Submit to Library?',
    })).toBeTruthy();
    expect(getByRole(dialog, 'alert').textContent).toBe(message);
    if (isEditingSubmission) {
      expect(dialog.textContent).toContain(
        "Save the changes you've made since your last save. To change the details of a locked item, send a message to the library."
      );
      expect(getByRole(dialog, 'button', { name: 'Save changes' }).hasAttribute('disabled')).toBe(true);
      expect(opener.disabled).toBe(true);
    } else {
      expect(getByRole(dialog, 'checkbox', { name: 'Email me a confirmation' })).toBeTruthy();
    }
    act(() => fireEvent.click(getByRole(document.body, 'button', { name: 'Cancel' })));
    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
    const focusTarget = becomesReadOnly ? mocks.contextValue.backButtonRef.current : opener;
    await vi.waitFor(() => expect(document.activeElement).toBe(focusTarget));
  });

  it('returns focus to the submit opener when Escape closes the dialog', () => {
    render(true, false);
    const opener = openDialog(true);

    act(() => fireEvent.keyDown(document.body, { key: 'Escape', code: 'Escape' }));

    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
    return vi.waitFor(() => expect(document.activeElement).toBe(opener));
  });
});
