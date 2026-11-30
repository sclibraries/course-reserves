import { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole, queryByRole, within } from '@testing-library/dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { CourseModal, type CourseData } from './CourseModal';
import { createCourseHandlers } from '@/handlers/folderHandlers';
import { useTermsStore } from '@/store/termsStore';
import { expectNoAxeViolations } from '@/test/expectNoAxeViolations';
import { notify } from '@/services/notify';

const mocks = vi.hoisted(() => ({
  notify: { success: vi.fn(), error: vi.fn(), info: vi.fn() },
}));

vi.mock('@/services/notify', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/services/notify')>(),
  notify: mocks.notify,
}));

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const course: CourseData = {
  courseCode: 'BIO 220',
  courseTitle: 'Synthetic Ecology',
  section: '01',
  instructors: 'A. Example, B. Reader',
  term: 'Fall 2026',
};

function ControlledCourseModal({ onSave, onOpenChange }: {
  onSave: (data: CourseData) => void | boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const [open, setOpen] = useState(true);
  return (
    <CourseModal
      open={open}
      onOpenChange={(nextOpen) => {
        onOpenChange(nextOpen);
        setOpen(nextOpen);
      }}
      onSave={onSave}
      initialData={course}
      isEditing
      submitted
    />
  );
}

describe('CourseModal submitted editing', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  beforeEach(() => {
    vi.clearAllMocks();
    useTermsStore.setState({ lastFetched: Date.now(), loading: false, error: null });
  });

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
    document.body.innerHTML = '';
  });

  async function renderModal(onSave: (data: CourseData) => void | boolean, onOpenChange = vi.fn()) {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(
      <ControlledCourseModal onOpenChange={onOpenChange} onSave={onSave} />,
    ));
    return onOpenChange;
  }

  it('keeps course details read-only, saves only the title, and supports the expected focus order', async () => {
    const updateReserve = vi.fn();
    const setCourseModalOpen = vi.fn();
    const handlers = createCourseHandlers('submission-1', updateReserve, setCourseModalOpen, true, true);
    const onSave = vi.fn(handlers.handleSaveCourse);
    await renderModal(onSave);

    const dialog = getByRole(document.body, 'dialog');
    const dialogQueries = within(dialog);
    const title = dialogQueries.getByRole('textbox', { name: /Course Title/ });
    expect(dialogQueries.queryByRole('textbox', { name: /Course Code/ })).toBeNull();
    expect(dialogQueries.queryByRole('textbox', { name: /Section/ })).toBeNull();
    expect(dialogQueries.queryByRole('textbox', { name: /Faculty\/Instructors/ })).toBeNull();
    expect(dialogQueries.queryByRole('textbox', { name: /Term/ })).toBeNull();
    expect(dialog.textContent).toContain('Library staff change these course details after submission.');
    expect(dialog.textContent).toContain('BIO 220');
    expect(dialog.textContent).toContain('01');
    expect(dialog.textContent).toContain('A. Example, B. Reader');
    expect(dialog.textContent).toContain('Fall 2026');

    const focusableNames = Array.from(dialog.querySelectorAll<HTMLElement>('input:not([disabled]), button:not([disabled])'))
      .map((element) => element instanceof HTMLInputElement
        ? element.value
        : element.getAttribute('aria-label') || element.textContent?.trim());
    expect(focusableNames).toEqual(['Synthetic Ecology', 'Cancel', 'Save Changes', 'Close']);
    title.focus();
    expect(document.activeElement).toBe(title);
    await expectNoAxeViolations(dialog);

    act(() => fireEvent.change(title, { target: { value: 'Updated Synthetic Ecology' } }));
    await act(async () => fireEvent.click(dialogQueries.getByRole('button', { name: 'Save Changes' })));

    expect(onSave).toHaveBeenCalledWith({ ...course, courseTitle: 'Updated Synthetic Ecology' });
    expect(updateReserve).toHaveBeenCalledWith('submission-1', { courseTitle: 'Updated Synthetic Ecology' });
    expect(setCourseModalOpen).toHaveBeenCalledWith(false);
    expect(notify.success).toHaveBeenCalledWith('Course details updated');
  });

  it('keeps submitted course edits open and reports an error when current request access refuses saving', async () => {
    const onOpenChange = vi.fn();
    const updateReserve = vi.fn();
    const setCourseModalOpen = vi.fn();
    const handlers = createCourseHandlers('submission-1', updateReserve, setCourseModalOpen, true, false);
    const onSave = vi.fn(handlers.handleSaveCourse);
    await renderModal(onSave, onOpenChange);
    const dialog = getByRole(document.body, 'dialog');
    const title = within(dialog).getByRole('textbox', { name: /Course Title/ });
    act(() => fireEvent.change(title, { target: { value: 'Unsaved title' } }));
    await act(async () => fireEvent.click(within(dialog).getByRole('button', { name: 'Save Changes' })));

    expect(notify.error).toHaveBeenCalledWith('This request can no longer be edited.');
    expect(notify.success).not.toHaveBeenCalled();
    expect(updateReserve).not.toHaveBeenCalled();
    expect(setCourseModalOpen).not.toHaveBeenCalled();
    expect(onOpenChange).not.toHaveBeenCalled();
    expect(queryByRole(document.body, 'dialog')).not.toBeNull();
    expect((within(dialog).getByRole('textbox', { name: /Course Title/ }) as HTMLInputElement).value).toBe('Unsaved title');
  });
});
