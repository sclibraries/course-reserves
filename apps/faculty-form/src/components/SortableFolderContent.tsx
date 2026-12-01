import { SortableContext } from '@dnd-kit/sortable';
import type { SortingStrategy } from '@dnd-kit/sortable';
import { CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { SortableItem } from './SortableItem';
import { X } from 'lucide-react';
import type { CourseFolder, CourseItem } from '../store/courseReservesStore';
import type { DiscoveryRecordReference } from '@/hooks/useOpenDiscoveryRecord';
import type { ItemControlState } from '@/utils/submittedLayoutChecks';
import type { MoveTarget } from '@/utils/listLayout';

interface SortableFolderContentProps {
  folder: CourseFolder & { items: CourseItem[] };
  requestCanEdit: boolean;
  newItemIds: string[];
  onEditItem: (item: CourseItem) => void;
  onDeleteItem: (itemId: string) => void;
  onViewFullRecord?: (record: DiscoveryRecordReference) => void;
  onRemoveItemFromFolder: (itemId: string) => void;
  onMoveItemInFolder: (folderId: string, itemId: string, direction: 'up' | 'down') => void;
  itemControlStates: ReadonlyMap<string, ItemControlState>;
  itemPositionById?: Map<string, number>;
  isDragDisabled?: boolean;
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
}

const noSortingStrategy: SortingStrategy = () => null;

export function SortableFolderContent({
  folder,
  requestCanEdit,
  newItemIds,
  onEditItem,
  onDeleteItem,
  onViewFullRecord,
  onRemoveItemFromFolder,
  onMoveItemInFolder,
  itemControlStates,
  itemPositionById,
  isDragDisabled = false,
  canDrop,
}: SortableFolderContentProps) {
  if (!folder.isOpen) return null;
  return (
    <CardContent className="pt-0">
      {folder.items.length > 0 ? (
        <SortableContext items={folder.items.map((item) => item.id)} strategy={noSortingStrategy}>
          <div className="space-y-2 ml-4 border-l border-muted pl-4">
            {folder.items.map((item, itemIndex) => {
              const itemPosition = itemPositionById?.get(item.id) ?? itemIndex;
              const controlState = itemControlStates.get(item.id)!;
              const removeReasonId = `${item.id}-lock-reason`;
              const removeReasonIds = controlState.reorderOnlyIn
                ? `${removeReasonId} ${item.id}-reorder-only-in`
                : removeReasonId;
              return (
                <div key={item.id} className="relative">
                  <SortableItem
                    item={item}
                    requestCanEdit={requestCanEdit}
                    isNew={newItemIds.includes(item.id)}
                    isDragDisabled={isDragDisabled}
                    canDrop={canDrop}
                    index={itemPosition}
                    positionLabel={`${folder.title} · ${itemPosition + 1}`}
                    totalItems={folder.items.length}
                    controlState={controlState}
                    onEdit={onEditItem}
                    onDelete={onDeleteItem}
                    onViewFullRecord={onViewFullRecord}
                    onMoveUp={() => onMoveItemInFolder(folder.id, item.id, 'up')}
                    onMoveDown={() => onMoveItemInFolder(folder.id, item.id, 'down')}
                    availableFolders={[]}
                    onRemoveFromFolder={onRemoveItemFromFolder}
                  />
                  <Button
                    variant="ghost"
                    size="sm"
                    className="absolute top-2 right-2 z-30 h-6 w-6 p-0 opacity-0 hover:opacity-100 focus:opacity-100 bg-background/80 hover:bg-background"
                    onClick={() => {
                      if (!controlState.moveOutRefusal) onRemoveItemFromFolder(item.id);
                    }}
                    aria-label={`Remove ${item.title} from folder`}
                    aria-disabled={Boolean(controlState.moveOutRefusal)}
                    aria-describedby={controlState.moveOutRefusal ? removeReasonIds : undefined}
                    title="Remove from folder"
                  >
                    <X className="h-3 w-3" />
                  </Button>
                </div>
              );
            })}
          </div>
        </SortableContext>
      ) : (
        <div className="ml-4 p-4 border border-dashed border-muted rounded-lg text-center text-sm text-muted-foreground">
          No items in this folder yet. Drag items here or use the folder actions.
        </div>
      )}
    </CardContent>
  );
}
