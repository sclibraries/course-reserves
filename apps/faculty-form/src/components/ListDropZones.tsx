import { useDndContext, useDroppable } from '@dnd-kit/core';
import type { CourseFolder, CourseItem } from '@/store/courseReservesStore';
import type { MoveTarget } from '@/utils/listLayout';
import { FOLDER_DROP_EDGE_RATIO, ITEM_DROP_BEFORE_RATIO } from '@/utils/listDropZone';

const itemZoneHeight = `${ITEM_DROP_BEFORE_RATIO * 100}%`;
const folderMiddleHeight = `${(1 - 2 * FOLDER_DROP_EDGE_RATIO) * 100}%`;
const folderEdgeHeight = `${FOLDER_DROP_EDGE_RATIO * 100}%`;

function DropZone({
  id,
  target,
  label,
  className,
  targetKind,
  targetFolderId,
  style,
  canDrop,
  allowedClassName,
}: {
  id: string;
  target: MoveTarget;
  label?: string;
  className: string;
  targetKind: 'folder' | 'item';
  targetFolderId?: string;
  style?: { height?: string };
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
  allowedClassName?: string;
}) {
  const { active } = useDndContext();
  const allowed = typeof active?.id === 'string' && canDrop?.(active.id, target) === true;
  const allowedClass = allowed ? allowedClassName ?? '' : '';
  const { setNodeRef, isOver } = useDroppable({
    id,
    disabled: !allowed,
    data: { type: 'drop-zone', dropTarget: target, targetKind, targetFolderId },
  });
  return (
    <div
      ref={setNodeRef}
      className={`${className} min-h-6 min-w-6 ${allowedClass} ${isOver && allowed ? 'border-blue-600 bg-blue-500/20 text-blue-900' : ''}`}
      data-drop-allowed={String(allowed)}
      data-testid={id}
      style={style}
    >
      {isOver && allowed && label && <span role="status">{label}</span>}
    </div>
  );
}

export function ItemDropZones({
  item,
  canDrop,
}: {
  item: CourseItem;
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
}) {
  return (
    <div className="absolute inset-0 z-20 flex flex-col pointer-events-none">
      <DropZone
        id={`drop-item-${item.id}-before`}
        target={{ before: item.id }}
        targetKind="item"
        targetFolderId={item.folderId}
        canDrop={canDrop}
        className="border-t-2 border-transparent pointer-events-auto"
        style={{ height: itemZoneHeight }}
      />
      <DropZone
        id={`drop-item-${item.id}-after`}
        target={{ after: item.id }}
        targetKind="item"
        targetFolderId={item.folderId}
        canDrop={canDrop}
        className="border-b-2 border-transparent pointer-events-auto"
        style={{ height: itemZoneHeight }}
      />
    </div>
  );
}

export function FolderDropZones({
  folder,
  canDrop,
}: {
  folder: CourseFolder;
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
}) {
  return (
    <div
      className="absolute inset-0 z-20 grid pointer-events-none"
      style={{ gridTemplateRows: `${folderEdgeHeight} ${folderMiddleHeight} ${folderEdgeHeight}` }}
    >
      <DropZone
        id={`drop-folder-${folder.id}-before`}
        target={{ before: folder.id }}
        targetKind="folder"
        canDrop={canDrop}
        className="border-t-2 border-transparent pointer-events-auto"
      />
      <DropZone
        id={`drop-folder-${folder.id}-into`}
        target={{ intoFolder: folder.id }}
        targetKind="folder"
        label={`Drop into ${folder.title}`}
        className="flex items-center justify-center rounded text-sm font-medium pointer-events-auto"
        allowedClassName="bg-blue-50/80 text-blue-700"
        canDrop={canDrop}
      />
      <DropZone
        id={`drop-folder-${folder.id}-after`}
        target={{ after: folder.id }}
        targetKind="folder"
        canDrop={canDrop}
        className="border-b-2 border-transparent pointer-events-auto"
      />
    </div>
  );
}
