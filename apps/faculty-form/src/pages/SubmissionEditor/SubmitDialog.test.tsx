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
    isEditingSubmission: true,
    isReadOnly: false,
    submitButtonRef: { current: null as HTMLButtonElement | null },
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

function DialogHarness({ initiallyOpen }: { initiallyOpen: boolean }) {
  const [open, setOpen] = useState(initiallyOpen);
  const [readOnly, setReadOnly] = useState(false);
  mocks.contextValue.isReadOnly = readOnly;
  mocks.setReadOnly = setReadOnly;
  return (
    <>
      <header>
        <Button type="button" variant="ghost" size="icon" aria-label="Back to dashboard">
          <span aria-hidden="true">←</span>
        </Button>
        <Button
          ref={(node) => { mocks.contextValue.submitButtonRef.current = node; }}
          type="button"
          disabled={readOnly}
          onClick={() => setOpen(true)}
        >
          Update Submission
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
    mocks.contextValue.isEditingSubmission = true;
    mocks.contextValue.isReadOnly = false;
    mocks.contextValue.submissionHandlers.confirmSubmit = vi.fn();
    mocks.contextValue.submitButtonRef.current = null;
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

  const render = (initiallyOpen = true) => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root!.render(<DialogHarness initiallyOpen={initiallyOpen} />));
  };

  const openDialog = () => {
    const opener = getByRole(document.body, 'button', { name: 'Update Submission' });
    opener.focus();
    act(() => fireEvent.click(opener));
    return opener;
  };

  it('renders confirmation content without DOM nesting warnings', () => {
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});

    render();

    const domNestingWarnings = consoleError.mock.calls.filter((call) =>
      String(call[0]).includes('validateDOMNesting')
    );

    expect(domNestingWarnings).toEqual([]);
  });

  it('disables Save changes while pending and sends only one request', async () => {
    let finishSubmit!: (result: { success: boolean; message?: string }) => void;
    const submit = new Promise<{ success: boolean; message?: string }>((resolve) => { finishSubmit = resolve; });
    const confirmSubmit = vi.fn(() => submit);
    mocks.contextValue.submissionHandlers.confirmSubmit = confirmSubmit;
    render(false);
    openDialog();

    act(() => fireEvent.click(getByRole(document.body, 'button', { name: 'Save changes' })));

    const pendingButton = getByRole(document.body, 'button', { name: 'Saving...' }) as HTMLButtonElement;
    expect(pendingButton.disabled).toBe(true);
    act(() => fireEvent.click(pendingButton));
    expect(confirmSubmit).toHaveBeenCalledTimes(1);

    await act(async () => { finishSubmit({ success: true }); await submit; });
    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
  });

  it('announces a locked save failure and restores focus to the enabled header fallback', async () => {
    mocks.contextValue.submissionHandlers.confirmSubmit = vi.fn(async () => {
      mocks.setReadOnly?.(true);
      return { success: false, message: 'This submission can no longer be edited' };
    });
    render(false);
    const opener = openDialog() as HTMLButtonElement;

    await act(async () => {
      fireEvent.click(getByRole(document.body, 'button', { name: 'Save changes' }));
      await Promise.resolve();
    });

    const dialog = getByRole(document.body, 'alertdialog');
    expect(getByRole(dialog, 'heading', { name: 'Update Submission?' })).toBeTruthy();
    expect(dialog.textContent).toContain(
      "Save the changes you've made since your last save. To change the details of a locked item, send a message to the library."
    );
    expect(getByRole(dialog, 'button', { name: 'Save changes' }).hasAttribute('disabled')).toBe(true);
    expect(getByRole(dialog, 'alert').textContent).toBe('This submission can no longer be edited');
    expect(opener.disabled).toBe(true);
    act(() => fireEvent.click(getByRole(document.body, 'button', { name: 'Cancel' })));
    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
    const fallback = getByRole(document.body, 'button', { name: 'Back to dashboard' });
    await vi.waitFor(() => expect(document.activeElement).toBe(fallback));
  });

  it('returns focus to the submit opener when Escape closes the dialog', () => {
    render(false);
    const opener = openDialog();

    act(() => fireEvent.keyDown(document.body, { key: 'Escape', code: 'Escape' }));

    expect(queryByRole(document.body, 'alertdialog')).toBeNull();
    return vi.waitFor(() => expect(document.activeElement).toBe(opener));
  });

});
