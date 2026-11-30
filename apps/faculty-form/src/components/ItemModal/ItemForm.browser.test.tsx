import { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole, within } from '@testing-library/dom';
import { page, userEvent } from '@vitest/browser/context';
import { afterEach, describe, expect, it } from 'vitest';
import ItemForm from './ItemForm';
import { CourseModal } from '../CourseModal';
import { type ItemData } from './itemFormData';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';
import { useTermsStore } from '@/store/termsStore';

function SubmittedCourseModalHarness() {
  const [open, setOpen] = useState(false);
  return (
    <>
      <button type="button" onClick={() => setOpen(true)}>Edit course details</button>
      <CourseModal
        open={open}
        onOpenChange={setOpen}
        onSave={() => true}
        initialData={{
          courseCode: 'BIO 220',
          courseTitle: 'Synthetic Ecology',
          section: '01',
          instructors: 'A. Example',
          term: 'Fall 2026',
        }}
        isEditing
        submitted
      />
    </>
  );
}

const ebook: ItemData = {
  materialType: 'Ebook',
  title: 'Synthetic electronic book',
  author: 'A. Example',
  citation: '',
  sourceLink: 'https://example.test/ebook',
  requestType: 'link-electronic',
  publicNote: '',
  assignedPages: '12-16',
};

describe('Faculty form controls in Chromium', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
  });

  it('reflows an Ebook form and has no WCAG 2.2 AA violations', async () => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(
      <ItemForm formData={ebook} setFormData={() => undefined} />,
    ));

    expect(document.body.textContent).toContain('Ebook');
    expect(document.getElementById('assignedPages')).not.toBeNull();
    await expectNoHorizontalOverflow();
    await expectNoAxeViolations();
  });

  it('reflows the submitted form without Full Citation and has no WCAG 2.2 AA violations', async () => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(
      <ItemForm formData={ebook} setFormData={() => undefined} submitted />,
    ));

    expect(document.body.textContent).toContain('Full citations can’t be changed after submission');
    expect(document.getElementById('citation')).toBeNull();
    await expectNoHorizontalOverflow();
    await expectNoAxeViolations();
  });

  it('reflows submitted course details and keeps keyboard focus within editable controls', async () => {
    useTermsStore.setState({ lastFetched: Date.now(), loading: false, error: null });
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(<SubmittedCourseModalHarness />));

    const opener = getByRole(document.body, 'button', { name: 'Edit course details' });
    opener.focus();
    await act(async () => fireEvent.click(opener));

    const dialog = getByRole(document.body, 'dialog');
    const dialogQueries = within(dialog);
    const title = dialogQueries.getByRole('textbox', { name: /Course Title/ });
    expect(dialogQueries.queryByRole('textbox', { name: /Course Code/ })).toBeNull();
    expect(dialog.textContent).toContain('Library staff change these course details after submission.');
    expect(document.activeElement).toBe(title);
    await userEvent.keyboard('{Tab}');
    expect(document.activeElement).toBe(dialogQueries.getByRole('button', { name: 'Cancel' }));
    await userEvent.keyboard('{Tab}');
    expect(document.activeElement).toBe(dialogQueries.getByRole('button', { name: 'Save Changes' }));

    await expectNoHorizontalOverflow([320, 768, 1280]);
    await expectNoAxeViolations(dialog);
  });
});
