import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { DndContext } from '@dnd-kit/core';
import { SortableContext, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { fireEvent, getAllByRole, getByRole, queryByRole } from '@testing-library/dom';
import type { CourseFolder, CourseItem } from '@/store/courseReservesStore';
import type { ItemControlState } from '@/utils/submittedLayoutChecks';
import { SortableFolderContent } from './SortableFolderContent';
import { SortableItem } from './SortableItem';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mountedCleanups = new Set<() => void>();

afterEach(() => {
  mountedCleanups.forEach((cleanup) => cleanup());
  mountedCleanups.clear();
});

describe('SortableItem ordering controls', () => {
  it('keeps the position label while disabling the up arrow at its container edge', () => {
    const onMoveUp = vi.fn();
    const onMoveDown = vi.fn();
    const rendered = renderItem({
      id: 'item-last',
      title: 'Synthetic article',
      materialType: 'article',
      status: 'draft',
    }, { onMoveUp, onMoveDown, canMoveUp: false, canMoveDown: true });

    expect(findButton(rendered.container, 'Move up')?.disabled).toBe(true);
    expect(findButton(rendered.container, 'Move down')?.disabled).toBe(false);
    expect(positionLabel(rendered.container)).toBe('5');

    rendered.cleanup();
  });

  it('disables the down arrow at the end of its container', () => {
    const rendered = renderItem({
      id: 'item-last',
      title: 'Synthetic article',
      materialType: 'article',
      status: 'draft',
    }, { onMoveUp: vi.fn(), onMoveDown: vi.fn(), canMoveDown: false });

    expect(findButton(rendered.container, 'Move down')?.disabled).toBe(true);
    rendered.cleanup();
  });

  it('keeps a refused drag handle focusable, describes it, and ignores Space', () => {
    const dragStart = vi.fn();
    const reason = 'Library staff are processing this item.';
    const rendered = renderItem({
      id: 'locked-item',
      backendItemId: 'server-locked-item',
      title: 'Locked synthetic article',
      materialType: 'article',
      status: 'draft',
      lock: { locked: true, reason },
      capabilities: { edit: false, delete: false, move: false, reorder: false },
    }, {
      onMoveUp: vi.fn(),
      onMoveDown: vi.fn(),
      onDragStart: dragStart,
      controlState: {
        canDrag: false,
        dragRefusal: reason,
        canMoveUp: false,
        canMoveDown: false,
        addFolderIds: [],
      },
    });

    const handle = getByRole(rendered.container, 'button', { name: 'Reorder item' }) as HTMLButtonElement;
    handle.focus();
    expect(document.activeElement).toBe(handle);
    expect(handle.getAttribute('aria-disabled')).toBe('true');
    expect(handle.getAttribute('aria-describedby')).toContain('locked-item-lock-reason');
    expect(document.getElementById('locked-item-lock-reason')?.textContent).toBe(reason);
    expect(handle.disabled).toBe(false);
    act(() => fireEvent.keyDown(handle, { key: ' ', code: 'Space' }));
    expect(dragStart).not.toHaveBeenCalled();

    rendered.cleanup();
  });

  it('shows a folder title and item position for nested items', () => {
    const rendered = renderFolderContent({
      id: 'week-1',
      title: 'Week 1',
      isOpen: true,
      itemIds: ['item-first', 'item-second'],
      items: [
        { id: 'item-first', title: 'First reading', materialType: 'article', status: 'draft' },
        { id: 'item-second', title: 'Second reading', materialType: 'article', status: 'draft' },
      ],
    });

    expect(positionLabels(rendered.container)).toEqual(['Week 1 · 1', 'Week 1 · 2']);
    rendered.cleanup();
  });

  it('refuses moving a locked item while keeping its reorder controls available', () => {
    const lockedItem: CourseItem = {
      id: 'locked-item',
      backendItemId: 'synthetic-server-item',
      title: 'Locked synthetic article',
      materialType: 'article',
      status: 'draft',
      lock: { locked: true, reason: 'Library staff are processing this item.' },
      capabilities: { edit: true, delete: true, move: false, reorder: true },
      folderId: 'week-1',
    };
    const folder: CourseFolder & { items: CourseItem[] } = {
      id: 'week-1',
      title: 'Week 1',
      isOpen: true,
      itemIds: ['item-before', lockedItem.id, 'item-after'],
      items: [
        { id: 'item-before', title: 'Before', materialType: 'book', status: 'draft', folderId: 'week-1' },
        lockedItem,
        { id: 'item-after', title: 'After', materialType: 'book', status: 'draft', folderId: 'week-1' },
      ],
    };
    const controlState: ItemControlState = {
      canDrag: true,
      canMoveUp: true,
      canMoveDown: true,
      moveOutRefusal: 'Library staff are processing this item.',
      addFolderIds: [],
      reorderOnlyIn: 'Week 1',
    };
    const controlStates = new Map<string, ItemControlState>(folder.items.map((item, index) => [
      item.id,
      item.id === lockedItem.id ? controlState : {
        canDrag: true,
        canMoveUp: index > 0,
        canMoveDown: index < folder.items.length - 1,
        addFolderIds: [],
      },
    ]));
    const onRemove = vi.fn();
    const rendered = renderFolderContent(folder, controlStates, onRemove);
    const row = getByRole(rendered.container, 'group', { name: 'Item row: Locked synthetic article' });
    const removeButtons = getAllByRole(rendered.container, 'button', {
      name: 'Remove Locked synthetic article from folder',
    });

    expect(removeButtons).toHaveLength(2);
    for (const button of removeButtons) {
      expect(button.getAttribute('aria-disabled')).toBe('true');
      expect(button.getAttribute('aria-describedby')).toBe('locked-item-lock-reason locked-item-reorder-only-in');
      button.focus();
      expect(document.activeElement).toBe(button);
      act(() => fireEvent.click(button));
    }
    expect(document.getElementById('locked-item-lock-reason')?.textContent)
      .toBe('Library staff are processing this item.');
    expect(onRemove).not.toHaveBeenCalled();
    expect(row.textContent).toContain('You can reorder this item within Week 1.');
    expect(getByRole(row, 'button', { name: 'Move up' }).hasAttribute('disabled')).toBe(false);
    expect(getByRole(row, 'button', { name: 'Move down' }).hasAttribute('disabled')).toBe(false);

    const deleteTrigger = getByRole(row, 'button', { name: 'Delete Locked synthetic article' });
    deleteTrigger.focus();
    act(() => fireEvent.click(deleteTrigger));
    expect(queryByRole(document.body, 'button', { name: 'Move out of folder' })).toBeNull();
    rendered.cleanup();
  });
});

function renderItem(
  item: CourseItem,
  props: {
    onMoveUp: () => void;
    onMoveDown: () => void;
    onDragStart?: () => void;
    canMoveUp?: boolean;
    canMoveDown?: boolean;
    controlState?: ItemControlState;
    onRemoveFromFolder?: (itemId: string) => void;
  }
) {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  act(() => root.render(
    <DndContext onDragStart={props.onDragStart}>
      <SortableContext items={[item.id]} strategy={verticalListSortingStrategy}>
        <SortableItem
          item={item}
          requestCanEdit
          index={4}
          totalItems={5}
          onEdit={vi.fn()}
          onMoveUp={props.onMoveUp}
          onMoveDown={props.onMoveDown}
          onRemoveFromFolder={props.onRemoveFromFolder}
          controlState={props.controlState ?? {
            canDrag: true,
            canMoveUp: props.canMoveUp ?? false,
            canMoveDown: props.canMoveDown ?? false,
            addFolderIds: [],
          }}
        />
      </SortableContext>
    </DndContext>
  ));

  const cleanup = () => {
    act(() => root.unmount());
    container.remove();
  };
  mountedCleanups.add(cleanup);
  return {
    container,
    cleanup: () => {
      mountedCleanups.delete(cleanup);
      cleanup();
    },
  };
}

function renderFolderContent(
  folder: CourseFolder & { items: CourseItem[] },
  itemControlStates: ReadonlyMap<string, ItemControlState> = new Map<string, ItemControlState>(
    folder.items.map((item, index) => [item.id, {
      canDrag: true,
      canMoveUp: index > 0,
      canMoveDown: index < folder.items.length - 1,
      addFolderIds: [],
    }]),
  ),
  onRemove = vi.fn(),
) {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  act(() => root.render(
    <DndContext>
      <SortableFolderContent
        folder={folder}
        requestCanEdit
        newItemIds={[]}
        onEditItem={vi.fn()}
        onDeleteItem={vi.fn()}
        onRemoveItemFromFolder={onRemove}
        onMoveItemInFolder={vi.fn()}
        itemControlStates={itemControlStates}
      />
    </DndContext>
  ));

  const cleanup = () => {
    act(() => root.unmount());
    container.remove();
  };
  mountedCleanups.add(cleanup);
  return {
    container,
    cleanup: () => {
      mountedCleanups.delete(cleanup);
      cleanup();
    },
  };
}

function findButton(container: HTMLElement, title: string) {
  return container.querySelector<HTMLButtonElement>(`button[title="${title}"]`);
}

function positionLabel(container: HTMLElement) {
  return positionLabels(container)[0];
}

function positionLabels(container: HTMLElement) {
  return Array.from(container.querySelectorAll('div'))
    .filter((element) => element.className.includes('rounded-full') && element.className.includes('h-8'))
    .map((element) => element.textContent?.trim());
}
