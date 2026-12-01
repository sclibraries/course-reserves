import { useSortable } from '@dnd-kit/sortable';
import { useDndContext } from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import { Card, CardHeader } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { StatusBadge } from "@/components/StatusBadge";
import { GripVertical } from "lucide-react";
import { ItemDropZones } from './ListDropZones';
import { SortableItemActions } from './SortableItemActions';
import { ItemLockNotice } from './ItemLockNotice';
import { canEditItem } from '@/utils/submittedEditCapabilities';
import { REQUEST_EDIT_ERROR, type ItemControlState } from '@/utils/submittedLayoutChecks';
import type { CourseItem, CourseFolder } from "../store/courseReservesStore";
import type { MoveTarget } from '@/utils/listLayout';
import type { DiscoveryRecordReference } from '@/hooks/useOpenDiscoveryRecord';

type ItemControlInput = Omit<ItemControlState, 'canDrag'> & { canDrag?: boolean };

interface SortableItemProps {
  item: CourseItem;
  requestCanEdit: boolean;
  isNew?: boolean;
  index: number;
  positionLabel?: string;
  totalItems?: number;
  controlState: ItemControlInput;
  onEdit: (item: CourseItem) => void;
  onMoveUp?: () => void;
  onMoveDown?: () => void;
  onDelete?: (itemId: string) => void;
  onViewFullRecord?: (record: DiscoveryRecordReference) => void;
  isDragDisabled?: boolean;
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
  availableFolders?: CourseFolder[];
  onAddToFolder?: (itemId: string, folderId: string) => void;
  onRemoveFromFolder?: (itemId: string) => void;
}

export const SortableItem = ({ 
  item, 
  requestCanEdit,
  isNew = false,
  index, 
  positionLabel,
  controlState: controlInput,
  onEdit, 
  onMoveUp, 
  onMoveDown,
  onDelete,
  onViewFullRecord,
  isDragDisabled = false,
  availableFolders = [],
  onAddToFolder,
  onRemoveFromFolder,
  canDrop,
}: SortableItemProps) => {
  const controlState: ItemControlState = {
    ...controlInput,
    canDrag: controlInput.canDrag === true,
    dragRefusal: controlInput.dragRefusal ?? (!requestCanEdit ? REQUEST_EDIT_ERROR : undefined),
  };
  const dragDisabled = isDragDisabled || controlState.canDrag !== true;
  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({ 
    id: item.id,
    disabled: dragDisabled,
    data: {
      type: 'Item',
      item,
    }
  });
  const { active } = useDndContext();

  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
    opacity: isDragging ? 0.5 : 1,
  };
  const isMoveUpDisabled = !controlState.canMoveUp;
  const isMoveDownDisabled = !controlState.canMoveDown;
  const canEdit = canEditItem(requestCanEdit, item, 'edit');
  const canDelete = canEditItem(requestCanEdit, item, 'delete');

  return (
    <Card
      ref={setNodeRef}
      style={style}
      role="group"
      aria-label={`Item row: ${item.title}`}
      className={`group relative ${isDragging ? 'shadow-lg ring-2 ring-primary' : 'hover:shadow-md'}`}
    >
      <CardHeader className="pb-3">
        <div className="flex items-start justify-between gap-3">
          {/* Position indicator and drag handle */}
          <div className="flex items-center gap-3 flex-shrink-0">
            {/* Position number */}
            <div className="bg-primary text-primary-foreground text-sm font-semibold rounded-full min-w-8 h-8 w-fit px-2 whitespace-nowrap flex items-center justify-center">
              {positionLabel ?? index + 1}
            </div>
            
            {/* Drag handle */}
            <button
              {...attributes}
              {...(!dragDisabled ? listeners : {})}
              aria-label="Reorder item"
              aria-disabled={isDragDisabled ? undefined : !controlState.canDrag}
              aria-describedby={!isDragDisabled && !controlState.canDrag
                ? `${attributes['aria-describedby'] ?? ''} ${item.id}-lock-reason`.trim()
                : attributes['aria-describedby']}
              className={`p-1 transition-colors ${
                dragDisabled
                  ? 'cursor-not-allowed text-muted-foreground/50' 
                  : 'cursor-grab active:cursor-grabbing text-muted-foreground hover:text-foreground'
              }`}
              disabled={isDragDisabled}
            >
              <GripVertical className="h-4 w-4" />
            </button>
          </div>

          {/* Item content */}
          <div className="flex-1 min-w-0">
            <div className="flex flex-wrap items-start justify-between gap-2 mb-2">
              <div className="min-w-0 flex-1 break-words">
                <h4 className="font-medium text-sm leading-tight">{item.title}</h4>
                {isNew && <Badge variant="outline" className="mt-1 text-xs">New</Badge>}
                {item.authors && (
                  <p className="text-sm text-muted-foreground mt-1">{item.authors}</p>
                )}
              </div>
              
              {/* Status badge */}
              <StatusBadge 
                status={
                  item.status === 'in-progress' ? 'partial' : 
                  item.status === 'needs-review' ? 'in-review' : 
                  item.status === 'complete' ? 'complete' : 'draft'
                } 
                className="text-xs flex-shrink-0 text-foreground"
              />
            </div>

            {/* Material type and additional info */}
            <div className="flex items-center gap-2 mb-2">
              <Badge variant="secondary" className="text-xs capitalize">
                {item.materialType}
              </Badge>
            </div>

            {/* Additional metadata */}
            <div className="space-y-1">
              {item.isbn && (
                <p className="text-xs text-muted-foreground">ISBN: {item.isbn}</p>
              )}
              {item.journalTitle && (
                <p className="text-xs text-muted-foreground">
                  {item.journalTitle}
                  {item.volume && `, Vol. ${item.volume}`}
                  {item.issue && `, Issue ${item.issue}`}
                </p>
              )}
              {item.pages && (
                <p className="text-xs text-muted-foreground">Pages: {item.pages}</p>
              )}
            </div>

            {item.notes && (
              <p className="text-xs text-muted-foreground mt-2 italic">
                Note: {item.notes}
              </p>
            )}
            {controlState.reorderOnlyIn && (
              <p id={`${item.id}-reorder-only-in`} className="break-words text-xs text-muted-foreground">
                You can reorder this item within {controlState.reorderOnlyIn}.
              </p>
            )}
            {item.lock?.kind != null ? <ItemLockNotice item={item} /> : !isDragDisabled && !controlState.canDrag && (
              <p id={`${item.id}-lock-reason`} className="break-words text-xs text-muted-foreground">
                {controlState.dragRefusal ?? item.lock?.reason ?? 'This item cannot be moved or reordered.'}
              </p>
            )}
          </div>

          <SortableItemActions
            item={item}
            requestCanEdit={requestCanEdit}
            controlState={controlState}
            canEdit={canEdit}
            canDelete={canDelete}
            onEdit={onEdit}
            onDelete={onDelete}
            onViewFullRecord={onViewFullRecord}
            onMoveUp={onMoveUp}
            onMoveDown={onMoveDown}
            isMoveUpDisabled={isMoveUpDisabled}
            isMoveDownDisabled={isMoveDownDisabled}
            availableFolders={availableFolders}
            onAddToFolder={onAddToFolder}
            onRemoveFromFolder={onRemoveFromFolder}
          />
        </div>
      </CardHeader>
      {active && <ItemDropZones item={item} canDrop={canDrop} />}
    </Card>
  );
};
