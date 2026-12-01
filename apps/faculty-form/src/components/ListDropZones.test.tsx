import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DndContext, KeyboardSensor, useDraggable, useSensor, useSensors } from '@dnd-kit/core';
import { fireEvent, getByRole } from '@testing-library/dom';
import type { CourseFolder } from '@/store/courseReservesStore';
import type { MoveTarget } from '@/utils/listLayout';
import { FolderDropZones } from './ListDropZones';

const dnd = vi.hoisted(() => ({
  dropZones: [] as Array<{ id: string; disabled?: boolean }>,
}));

vi.mock('@dnd-kit/core', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@dnd-kit/core')>();
  return {
    ...actual,
    useDroppable: (options: { id: string; disabled?: boolean }) => {
      dnd.dropZones.push(options);
      return actual.useDroppable(options);
    },
  };
});

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

describe('ListDropZones', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    dnd.dropZones = [];
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
  });

  it('disables a refused into-zone and omits its blue affordance and label', () => {
    const folder: CourseFolder = { id: 'other-folder', title: 'Week Two', isOpen: true, itemIds: [] };
    const canDrop = (_activeId: string, target: MoveTarget) => !('intoFolder' in target);
    const onDragStart = vi.fn();

    act(() => root.render(
      <ActiveDragScenario folder={folder} canDrop={canDrop} onDragStart={onDragStart} />,
    ));

    const dragHandle = getByRole(container, 'button', { name: 'Locked item' });
    dragHandle.focus();
    act(() => fireEvent.keyDown(dragHandle, { key: ' ', code: 'Space' }));
    expect(onDragStart).toHaveBeenCalledOnce();

    const intoZone = container.querySelectorAll<HTMLElement>('[data-drop-allowed]')[1];
    const options = dnd.dropZones.filter(({ id }) => id === 'drop-folder-other-folder-into');
    const intoOptions = options[options.length - 1];
    expect(intoOptions?.disabled).toBe(true);
    expect(intoZone.getAttribute('data-drop-allowed')).toBe('false');
    expect(intoZone.getAttribute('aria-label')).toBeNull();
    expect(intoZone.textContent).toBe('');
    expect(intoZone.className).not.toContain('bg-blue-50');
  });
});

function ActiveDragScenario({
  folder,
  canDrop,
  onDragStart,
}: {
  folder: CourseFolder;
  canDrop: (activeId: string, target: MoveTarget) => boolean;
  onDragStart: () => void;
}) {
  const sensors = useSensors(useSensor(KeyboardSensor));
  return (
    <DndContext sensors={sensors} onDragStart={onDragStart}>
      <DragHandle />
      <FolderDropZones folder={folder} canDrop={canDrop} />
    </DndContext>
  );
}

function DragHandle() {
  const { attributes, listeners, setNodeRef } = useDraggable({ id: 'locked-item' });
  return <button ref={setNodeRef} {...attributes} {...listeners}>Locked item</button>;
}
