import { DndContext } from '@dnd-kit/core';
import { SortableContext, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { fireEvent, getByRole, getByText, queryByRole } from '@testing-library/dom';
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';
import type { CourseItem } from '@/store/courseReservesStore';
import { SortableItem } from '@/components/SortableItem';
import SubmissionEditorContext, { type SubmissionEditorContextValue } from './SubmissionEditorContext';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const lockedItem: CourseItem = {
  id: 'material-new-31', backendItemId: '31', backendKind: 'new',
  title: 'Locked synthetic reserve item', materialType: 'book', status: 'draft',
  lock: { locked: true, kind: 'processing', reason: 'Library staff are processing this item.' },
  capabilities: { edit: false, delete: false, move: false, reorder: true },
};

describe('Submission editor item capabilities in Chromium', () => {
  let container: HTMLDivElement | null = null;
  let root: Root | null = null;

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    container = null;
    root = null;
  });

  it('shows the composer for editable requests and a request-page link for read-only requests', async () => {
    const onItemMessage = vi.fn(async () => {});
    renderEditor(false, onItemMessage);

    const row = getByRole(document.body, 'group', { name: 'Item row: Locked synthetic reserve item' });
    const actions = getByRole(row, 'group', { name: 'Actions for Locked synthetic reserve item' });
    const opener = getByRole(row, 'button', { name: 'Send a message about Locked synthetic reserve item' });
    const notice = getByText(row, 'Library staff are processing this item.').parentElement;
    expect(notice?.contains(opener)).toBe(true);
    await expectNoAxeViolations(notice!);
    await expectNoAxeViolations(actions);
    await expectNoAxeViolations(opener);

    opener.focus();
    await act(async () => fireEvent.click(opener));
    const dialog = getByRole(document.body, 'dialog');
    await expectNoAxeViolations(dialog);
    await expectNoHorizontalOverflow([320, 768, 1280]);

    act(() => fireEvent.click(getByRole(dialog, 'button', { name: 'Cancel' })));
    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());
    expect(document.activeElement).toBe(opener);

    act(() => root?.unmount());
    container?.remove();
    root = null;
    container = null;
    renderEditor(true, onItemMessage);

    const readOnlyRow = getByRole(document.body, 'group', { name: 'Item row: Locked synthetic reserve item' });
    const requestLink = getByRole(readOnlyRow, 'link', { name: 'Send a message from the request page' });
    const readOnlyNotice = getByText(readOnlyRow, 'Library staff are processing this item.').parentElement;
    expect(requestLink.getAttribute('href')).toBe('/submission/submission-synthetic');
    expect(requestLink.closest('fieldset[disabled]')).not.toBeNull();
    expect(queryByRole(readOnlyRow, 'button', { name: 'Send a message about Locked synthetic reserve item' })).toBeNull();
    await expectNoAxeViolations(readOnlyNotice!);
  });

  function renderEditor(isReadOnly: boolean, sendItemMessage: SubmissionEditorContextValue['sendItemMessage']) {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    const context = {
      id: 'submission-synthetic',
      isReadOnly,
      sendItemMessage,
    } as unknown as SubmissionEditorContextValue;

    act(() => root?.render(
      <MemoryRouter>
        <SubmissionEditorContext.Provider value={context}>
          <main>
            <h1>Submission items</h1>
            <fieldset disabled={isReadOnly}>
              <DndContext>
                <SortableContext items={[lockedItem.id]} strategy={verticalListSortingStrategy}>
                  <SortableItem
                    item={lockedItem}
                    requestCanEdit={!isReadOnly}
                    index={0}
                    totalItems={1}
                    onEdit={() => {}}
                  />
                </SortableContext>
              </DndContext>
            </fieldset>
          </main>
        </SubmissionEditorContext.Provider>
      </MemoryRouter>,
    ));
  }
});
