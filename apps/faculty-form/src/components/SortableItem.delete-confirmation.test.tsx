import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { fireEvent, getByRole } from '@testing-library/dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { DndContext } from '@dnd-kit/core';
import { SortableContext, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { expectNoAxeViolations } from '@/test/expectNoAxeViolations';
import type { CreateMessageRequest } from '@/services/api/communications';
import type { CourseItem } from '@/store/courseReservesStore';
import { REQUEST_EDIT_ERROR } from '@/utils/submittedLayoutChecks';
import SubmissionEditorContext, { type SubmissionEditorContextValue } from '@/pages/SubmissionEditor/SubmissionEditorContext';
import { SortableItem } from './SortableItem';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mountedCleanupCallbacks = new Set<() => void>();

afterEach(() => {
  mountedCleanupCallbacks.forEach((cleanup) => cleanup());
  mountedCleanupCallbacks.clear();
});

describe('SortableItem delete confirmation', () => {
  it('asks before deleting an ungrouped item', () => {
    const onDelete = vi.fn();
    const rendered = renderItem({
      id: 'item-ungrouped',
      title: 'Synthetic article',
      materialType: 'article',
      status: 'draft',
    }, onDelete);

    act(() => rendered.container.querySelector<HTMLButtonElement>('[title="Delete item"]')?.click());

    expect(onDelete).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain("Delete 'Synthetic article' from your list?");
    expect(findButton('Delete')).toBeTruthy();
    expect(findButton('Cancel')).toBeTruthy();
    expect(findButton('Move out of folder')).toBeFalsy();

    act(() => findButton('Delete')?.click());
    expect(onDelete).toHaveBeenCalledWith('item-ungrouped');
    rendered.cleanup();
  });

  it('leaves an item in the list when deletion is cancelled', () => {
    const onDelete = vi.fn();
    const rendered = renderItem({
      id: 'item-cancelled',
      title: 'Synthetic chapter',
      materialType: 'article',
      status: 'draft',
    }, onDelete);

    act(() => rendered.container.querySelector<HTMLButtonElement>('[title="Delete item"]')?.click());
    act(() => findButton('Cancel')?.click());

    expect(onDelete).not.toHaveBeenCalled();
    rendered.cleanup();
  });

  it('offers to move a foldered item out of its folder', () => {
    const onDelete = vi.fn();
    const onRemoveFromFolder = vi.fn();
    const rendered = renderItem({
      id: 'item-foldered',
      title: 'Synthetic chapter',
      materialType: 'article',
      status: 'draft',
      folderId: 'folder-1',
    }, onDelete, onRemoveFromFolder);

    act(() => rendered.container.querySelector<HTMLButtonElement>('[title="Delete item"]')?.click());

    expect(document.body.textContent).toContain("Delete 'Synthetic chapter' from your list?");
    expect(findButton('Move out of folder')).toBeTruthy();
    expect(onDelete).not.toHaveBeenCalled();

    act(() => findButton('Move out of folder')?.click());
    expect(onRemoveFromFolder).toHaveBeenCalledWith('item-foldered');
    expect(onDelete).not.toHaveBeenCalled();
    rendered.cleanup();
  });

  it('describes disabled actions when a read-only request has no item lock', () => {
    const item = {
      id: 'material-local-15',
      title: 'Synthetic local item',
      materialType: 'book',
      status: 'draft',
    } satisfies CourseItem;
    const rendered = renderItem(item, vi.fn(), undefined, false);
    const edit = getByRole(rendered.container, 'button', { name: 'Edit Synthetic local item' });
    const remove = getByRole(rendered.container, 'button', { name: 'Delete Synthetic local item' });
    const reasonId = `${item.id}-lock-reason`;

    expect(edit.getAttribute('aria-disabled')).toBe('true');
    expect(remove.getAttribute('aria-disabled')).toBe('true');
    expect(edit.getAttribute('aria-describedby')).toBe(reasonId);
    expect(remove.getAttribute('aria-describedby')).toBe(reasonId);
    expect(document.getElementById(reasonId)?.textContent).toBe('This request can no longer be edited.');
    rendered.cleanup();
  });

  it('describes denied actions and sends locked-item messages with the correct resource ids', async () => {
    const onDelete = vi.fn();
    const onEdit = vi.fn();
    const onItemMessage = vi.fn(async (_request: CreateMessageRequest) => {});
    const newItem: CourseItem = {
      id: 'material-new-31', backendItemId: '31', backendKind: 'new',
      title: 'Locked new item', materialType: 'book', status: 'complete',
      lock: { locked: true, kind: 'processing', reason: 'This new item is being processed.' },
      capabilities: { edit: false, delete: false, move: false, reorder: true },
    };
    const legacyItem: CourseItem = {
      id: 'material-reuse-42', backendItemId: '42', backendKind: 'reuse', isReuse: true,
      title: 'Locked legacy item', materialType: 'book', status: 'complete',
      lock: { locked: true, kind: 'processing', reason: 'This legacy item is being processed.' },
      capabilities: { edit: false, delete: false, move: false, reorder: true },
    };
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root: Root = createRoot(container);
    const cleanup = () => {
      act(() => root.unmount());
      container.remove();
    };
    mountedCleanupCallbacks.add(cleanup);
    act(() => root.render(
      <SubmissionEditorContext.Provider value={{
        id: 'submission-message-test',
        reserve: {} as SubmissionEditorContextValue['reserve'],
        isReadOnly: false,
        sendItemMessage: onItemMessage,
      } as unknown as SubmissionEditorContextValue}>
        <main>
          <DndContext>
            <SortableContext items={[newItem.id, legacyItem.id]} strategy={verticalListSortingStrategy}>
              {[newItem, legacyItem].map((item) => (
                <SortableItem
                  key={item.id}
                  item={item}
                  requestCanEdit
                  index={0}
                  totalItems={2}
                  controlState={{ canDrag: true, canMoveUp: false, canMoveDown: false, addFolderIds: [] }}
                  onEdit={onEdit}
                  onDelete={onDelete}
                />
              ))}
            </SortableContext>
          </DndContext>
        </main>
      </SubmissionEditorContext.Provider>,
    ));

    const row = getByRole(container, 'group', { name: 'Item row: Locked new item' });
    const edit = getByRole(row, 'button', { name: 'Edit Locked new item' });
    const deleteTrigger = getByRole(row, 'button', { name: 'Delete Locked new item' });
    expect(edit.getAttribute('aria-disabled')).toBe('true');
    expect(deleteTrigger.getAttribute('aria-disabled')).toBe('true');
    const reasonId = edit.getAttribute('aria-describedby');
    expect(reasonId).toBeTruthy();
    expect(reasonId).toBe('material-new-31-lock-reason');
    expect(document.getElementById(reasonId!)?.textContent).toBe('This new item is being processed.');
    act(() => fireEvent.click(edit));
    act(() => fireEvent.click(deleteTrigger));
    expect(onEdit).not.toHaveBeenCalled();
    expect(onDelete).not.toHaveBeenCalled();
    expect(container.querySelector('[role="alertdialog"]')).toBeNull();
    await expectNoAxeViolations(row);
    await expectNoAxeViolations(getByRole(row, 'group', { name: 'Actions for Locked new item' }));

    const newMessageButton = getByRole(row, 'button', { name: 'Send a message about Locked new item' });
    expect(newMessageButton.closest('fieldset[disabled]')).toBeNull();
    newMessageButton.focus();
    await act(async () => fireEvent.click(newMessageButton));
    const newDialog = getByRole(document.body, 'dialog');
    await expectNoAxeViolations(newDialog);
    act(() => fireEvent.change(getByRole(newDialog, 'textbox', { name: 'Message *' }), {
      target: { value: 'Please check this synthetic new item.' },
    }));
    await act(async () => fireEvent.click(getByRole(newDialog, 'button', { name: 'Send Message' })));
    expect(onItemMessage.mock.calls[0]?.[0]).toMatchObject({ resource_id: 31 });
    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());

    const legacyRow = getByRole(container, 'group', { name: 'Item row: Locked legacy item' });
    const legacyMessageButton = getByRole(legacyRow, 'button', { name: 'Send a message about Locked legacy item' });
    legacyMessageButton.focus();
    await act(async () => fireEvent.click(legacyMessageButton));
    const legacyDialog = getByRole(document.body, 'dialog');
    act(() => fireEvent.change(getByRole(legacyDialog, 'textbox', { name: 'Message *' }), {
      target: { value: 'Please check this synthetic legacy item.' },
    }));
    await act(async () => fireEvent.click(getByRole(legacyDialog, 'button', { name: 'Send Message' })));
    expect(onItemMessage.mock.calls[1]?.[0].resource_id).toBeUndefined();
    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());
    cleanup();
    mountedCleanupCallbacks.delete(cleanup);
  });
});

function renderItem(
  item: CourseItem,
  onDelete: (itemId: string) => void,
  onRemoveFromFolder?: (itemId: string) => void,
  requestCanEdit = true
) {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  act(() => root.render(
    <DndContext>
      <SortableContext items={[item.id]} strategy={verticalListSortingStrategy}>
        <SortableItem
          item={item}
          requestCanEdit={requestCanEdit}
          index={0}
          totalItems={1}
          controlState={{
            canDrag: requestCanEdit,
            dragRefusal: requestCanEdit ? undefined : REQUEST_EDIT_ERROR,
            canMoveUp: false,
            canMoveDown: false,
            addFolderIds: [],
          }}
          onEdit={vi.fn()}
          onDelete={onDelete}
          onRemoveFromFolder={onRemoveFromFolder}
        />
      </SortableContext>
    </DndContext>
  ));
  mountedCleanupCallbacks.add(cleanup);

  return {
    container,
    cleanup: () => {
      mountedCleanupCallbacks.delete(cleanup);
      cleanup();
    },
  };

  function cleanup() {
    act(() => root.unmount());
    container.remove();
  }
}

function findButton(label: string) {
  return Array.from(document.body.querySelectorAll('button'))
    .find((button) => button.textContent?.trim() === label);
}
