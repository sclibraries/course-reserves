import { DndContext } from '@dnd-kit/core';
import { SortableContext, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { fireEvent, getByRole } from '@testing-library/dom';
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';
import type { CourseItem } from '@/store/courseReservesStore';
import { ItemLockNotice } from '@/components/ItemLockNotice';
import { SortableItem } from '@/components/SortableItem';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const lockedItem: CourseItem = {
  id: 'material-new-31', backendItemId: '31', backendKind: 'new',
  title: 'Locked synthetic reserve item', materialType: 'book', status: 'draft',
  lock: { locked: true, kind: 'staff', reason: 'Library staff are processing this item.' },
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

  it('keeps the lock message available outside the disabled list and returns focus on close', async () => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => root?.render(
      <main>
        <h1>Submission items</h1>
        <ItemLockNotice item={lockedItem} onSubmit={vi.fn(async () => {})} />
        <fieldset disabled>
          <DndContext>
            <SortableContext items={[lockedItem.id]} strategy={verticalListSortingStrategy}>
              <SortableItem
                item={lockedItem}
                requestCanEdit={false}
                index={0}
                totalItems={1}
                onEdit={() => {}}
              />
            </SortableContext>
          </DndContext>
        </fieldset>
      </main>,
    ));

    const opener = getByRole(document.body, 'button', { name: 'Send a message about Locked synthetic reserve item' });
    expect(opener.closest('fieldset[disabled]')).toBeNull();
    opener.focus();
    await act(async () => fireEvent.click(opener));

    const dialog = getByRole(document.body, 'dialog');
    const notice = getByRole(document.body, 'region', { name: 'Locked item: Locked synthetic reserve item' });
    const actions = getByRole(document.body, 'group', { name: 'Actions for Locked synthetic reserve item' });
    await expectNoAxeViolations(notice);
    await expectNoAxeViolations(actions);
    await expectNoAxeViolations(dialog);
    await expectNoHorizontalOverflow([320, 768, 1280]);

    act(() => fireEvent.click(getByRole(dialog, 'button', { name: 'Cancel' })));
    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());
    expect(document.activeElement).toBe(opener);
  });
});
