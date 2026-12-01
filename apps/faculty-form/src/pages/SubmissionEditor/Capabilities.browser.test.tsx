import { DndContext, KeyboardSensor, PointerSensor, useSensor, useSensors } from '@dnd-kit/core';
import { SortableContext, sortableKeyboardCoordinates, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { fireEvent, getByRole, getByTestId, getByText, queryByRole } from '@testing-library/dom';
import { act, type ReactNode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { userEvent } from '@vitest/browser/context';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { expectNoAxeViolations, expectNoHorizontalOverflow } from '@/test/browser';
import type { CourseFolder, CourseItem, CourseReserve } from '@/store/courseReservesStore';
import { getLayoutState } from '@/store/reserve/layoutState';
import { dropAllowed, folderChangeRefusal, itemControlState } from '@/utils/submittedLayoutChecks';
import type { MoveTarget } from '@/utils/listLayout';
import { SortableFolder } from '@/components/SortableFolder';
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

  it('keeps folder controls accessible around locked items and ambiguous folders', async () => {
    const lockedFolderItem: CourseItem = { ...lockedItem, folderId: 'folder-locked' };
    const beforeItem: CourseItem = {
      id: 'material-browser-32',
      title: 'Synthetic chapter before',
      materialType: 'chapter',
      status: 'draft',
      folderId: 'folder-locked',
    };
    const afterItem: CourseItem = {
      ...beforeItem,
      id: 'material-browser-33',
      title: 'Synthetic chapter after',
    };
    const lockedFolder: CourseFolder & { items: CourseItem[] } = {
      id: 'folder-locked',
      title: 'Week One',
      isOpen: true,
      itemIds: [beforeItem.id, lockedItem.id, afterItem.id],
      items: [beforeItem, lockedFolderItem, afterItem],
    };
    const ambiguousFolder: CourseFolder & { items: CourseItem[] } = {
      id: 'folder-ambiguous',
      title: 'Week Two',
      isOpen: true,
      itemIds: [],
      ambiguous: true,
      items: [],
    };
    const reserve: CourseReserve = {
      id: 'submission-synthetic',
      courseCode: 'BIO 220',
      courseTitle: 'Synthetic Ecology',
      section: '01',
      instructors: 'Test Faculty',
      term: 'Fall 2026',
      status: 'submitted',
      items: [beforeItem, lockedFolderItem, afterItem],
      folders: [lockedFolder, ambiguousFolder],
      layout: [
        { kind: 'folder', id: lockedFolder.id },
        { kind: 'folder', id: ambiguousFolder.id },
      ],
      canEdit: true,
      lastUpdated: 'Dec 1, 2026',
    };
    const layout = getLayoutState(reserve);
    const canDrop = (activeId: string, target: MoveTarget) => dropAllowed(layout, activeId, target, true);
    const itemControlStates = new Map<string, ReturnType<typeof itemControlState>>(reserve.items.map((item) => [
      item.id,
      itemControlState(layout, item.id, true),
    ] as const));
    const context = {
      id: reserve.id,
      reserve,
      isReadOnly: false,
      sendItemMessage: vi.fn(async () => {}),
    } as unknown as SubmissionEditorContextValue;

    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root?.render(
      <SubmissionEditorContext.Provider value={context}>
        <main>
          <h1>Submission items</h1>
          <KeyboardDndContext>
            <SortableContext items={[lockedFolder.id, ambiguousFolder.id]} strategy={verticalListSortingStrategy}>
              <div data-testid="locked-folder">
                <SortableFolder
                  folder={lockedFolder}
                  requestCanEdit
                  index={0}
                  onEditItem={() => undefined}
                  onDeleteItem={() => undefined}
                  onUpdateFolder={() => undefined}
                  onDeleteFolder={() => undefined}
                  onToggleFolder={() => undefined}
                  onAddMaterials={() => undefined}
                  changeRefusal={folderChangeRefusal(reserve, lockedFolder.id, true)}
                  itemControlStates={itemControlStates}
                  onRemoveItemFromFolder={() => undefined}
                  onMoveItemInFolder={() => undefined}
                  onMoveFolderUp={() => undefined}
                  onMoveFolderDown={() => undefined}
                  canMoveFolderUp={false}
                  canMoveFolderDown
                  canDrop={canDrop}
                />
              </div>
              <div data-testid="ambiguous-folder">
                <SortableFolder
                  folder={ambiguousFolder}
                  requestCanEdit
                  index={1}
                  onEditItem={() => undefined}
                  onDeleteItem={() => undefined}
                  onUpdateFolder={() => undefined}
                  onDeleteFolder={() => undefined}
                  onToggleFolder={() => undefined}
                  onAddMaterials={() => undefined}
                  changeRefusal={folderChangeRefusal(reserve, ambiguousFolder.id, true)}
                  addMaterialsRefusal={folderChangeRefusal(reserve, ambiguousFolder.id, true)}
                  itemControlStates={itemControlStates}
                  onRemoveItemFromFolder={() => undefined}
                  onMoveItemInFolder={() => undefined}
                  onMoveFolderUp={() => undefined}
                  onMoveFolderDown={() => undefined}
                  canMoveFolderUp
                  canMoveFolderDown={false}
                  canDrop={canDrop}
                />
              </div>
            </SortableContext>
          </KeyboardDndContext>
        </main>
      </SubmissionEditorContext.Provider>,
    ));

    const lockedFolderNode = getByTestId(document.body, 'locked-folder');
    const ambiguousFolderNode = getByTestId(document.body, 'ambiguous-folder');
    expect(getByRole(lockedFolderNode, 'button', { name: 'Add materials' }).getAttribute('aria-disabled'))
      .toBe('false');
    expect(getByRole(ambiguousFolderNode, 'button', { name: 'Add materials' }).getAttribute('aria-disabled'))
      .toBe('true');

    const lockedItemRow = getByRole(lockedFolderNode, 'group', { name: 'Item row: Locked synthetic reserve item' });
    const itemHandle = getByRole(lockedItemRow, 'button', { name: 'Reorder item' });
    itemHandle.focus();
    await userEvent.keyboard('{Space}');
    await expect.poll(() => ambiguousFolderNode.querySelectorAll('[data-drop-allowed]')[1]?.getAttribute('data-drop-allowed'))
      .toBe('false');
    const beforeSiblingZone = lockedFolderNode.querySelector<HTMLElement>(
      '[data-testid="drop-item-material-browser-32-before"]',
    );
    await expect.poll(() => beforeSiblingZone?.getAttribute('data-drop-allowed')).toBe('true');
    expect(beforeSiblingZone?.offsetWidth).toBeGreaterThanOrEqual(24);
    expect(beforeSiblingZone?.offsetHeight).toBeGreaterThanOrEqual(24);
    await expect.poll(() => lockedFolderNode.querySelector('[data-testid="drop-item-material-browser-33-after"]')
      ?.getAttribute('data-drop-allowed')).toBe('true');
    await expectNoAxeViolations(getByRole(document.body, 'main'));
    await expectNoHorizontalOverflow([320, 768, 1280]);
    await userEvent.keyboard('{Escape}');
    await expect.poll(() => document.querySelectorAll('[data-drop-allowed]')).toHaveLength(0);

    await expectNoAxeViolations(lockedFolderNode);
    await expectNoAxeViolations(ambiguousFolderNode);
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
                    controlState={{ canDrag: !isReadOnly, canMoveUp: false, canMoveDown: false, addFolderIds: [] }}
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

  function KeyboardDndContext({ children }: { children: ReactNode }) {
    const sensors = useSensors(
      useSensor(PointerSensor),
      useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
    );
    return <DndContext sensors={sensors}>{children}</DndContext>;
  }
});
