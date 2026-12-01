import { useSortable } from '@dnd-kit/sortable';
import { useDndContext } from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import { Card, CardHeader } from "@/components/ui/card";
import { GripVertical } from "lucide-react";
import { SortableFolderContent } from './SortableFolderContent';
import { SortableFolderTitle } from './SortableFolderTitle';
import { FolderDropZones } from './ListDropZones';
import { SortableFolderActions } from './SortableFolderActions';
import type { CourseFolder, CourseItem } from "../store/courseReservesStore";
import type { DiscoveryRecordReference } from '@/hooks/useOpenDiscoveryRecord';
import type { ItemControlState } from '@/utils/submittedLayoutChecks';
import type { MoveTarget } from '@/utils/listLayout';

interface SortableFolderProps {
  folder: CourseFolder & { items: CourseItem[] };
  requestCanEdit: boolean;
  index: number;
  onEditItem: (item: CourseItem) => void;
  onDeleteItem: (itemId: string) => void;
  onViewFullRecord?: (record: DiscoveryRecordReference) => void;
  onUpdateFolder: (folderId: string, updates: Partial<Pick<CourseFolder, 'title' | 'description' | 'isOpen'>>) => void;
  onDeleteFolder: (folderId: string) => void;
  onToggleFolder: (folderId: string) => void;
  onAddMaterials?: (folderId: string) => void;
  changeRefusal?: string;
  addMaterialsRefusal?: string;
  itemControlStates: ReadonlyMap<string, ItemControlState>;
  newItemIds?: string[];
  onRemoveItemFromFolder: (itemId: string) => void;
  onMoveItemInFolder: (folderId: string, itemId: string, direction: 'up' | 'down') => void;
  onMoveFolderUp: () => void;
  onMoveFolderDown: () => void;
  canMoveFolderUp: boolean;
  canMoveFolderDown: boolean;
  itemPositionById?: Map<string, number>;
  isDragDisabled?: boolean;
  canDrop?: (activeId: string, target: MoveTarget) => boolean;
}

export const SortableFolder = ({ 
  folder,
  requestCanEdit,
  index,
  onEditItem,
  onDeleteItem,
  onViewFullRecord,
  onUpdateFolder,
  onDeleteFolder,
  onToggleFolder,
  onAddMaterials,
  changeRefusal,
  addMaterialsRefusal,
  itemControlStates,
  newItemIds = [],
  onRemoveItemFromFolder,
  onMoveItemInFolder,
  onMoveFolderUp,
  onMoveFolderDown,
  canMoveFolderUp,
  canMoveFolderDown,
  itemPositionById,
  isDragDisabled = false,
  canDrop,
}: SortableFolderProps) => {
  const dragDisabled = isDragDisabled || !requestCanEdit;
  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({ 
    id: folder.id,
    disabled: dragDisabled,
    data: {
      type: 'Folder',
      folder,
    }
  });
  const { active } = useDndContext();

  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
    opacity: isDragging ? 0.5 : 1,
  };

  const handleToggle = () => {
    onToggleFolder(folder.id);
  };

  return (
    <Card
      style={style}
      className={`group relative border-l-4 border-l-blue-500 ${
        isDragging 
          ? 'shadow-lg ring-2 ring-primary' 
          : 'hover:shadow-md'
      }`}
    >
      <CardHeader ref={setNodeRef} className="relative pb-3">
        <div className="flex flex-wrap items-center gap-3">
          <div className="flex items-center gap-3 flex-shrink-0">
            <div className="bg-blue-500/10 text-blue-600 text-sm font-semibold rounded-full w-8 h-8 flex items-center justify-center">
              {index + 1}
            </div>
            
            <button
              {...attributes}
              {...(!dragDisabled ? listeners : {})}
              aria-label="Reorder folder"
              className={`p-1 transition-colors ${
                dragDisabled
                  ? 'cursor-not-allowed text-muted-foreground/50' 
                  : 'cursor-grab active:cursor-grabbing text-muted-foreground hover:text-foreground'
              }`}
              disabled={dragDisabled}
            >
              <GripVertical className="h-4 w-4" />
            </button>
          </div>

          <SortableFolderTitle folder={folder} onToggle={handleToggle} />

          <SortableFolderActions
            folder={folder}
            changeRefusal={changeRefusal}
            addMaterialsRefusal={addMaterialsRefusal}
            canMoveUp={canMoveFolderUp}
            canMoveDown={canMoveFolderDown}
            onAddMaterials={onAddMaterials}
            onMoveUp={onMoveFolderUp}
            onMoveDown={onMoveFolderDown}
            onUpdateFolder={onUpdateFolder}
            onDeleteFolder={onDeleteFolder}
          />
        </div>
        {active && <FolderDropZones folder={folder} canDrop={canDrop} />}
      </CardHeader>

      <SortableFolderContent
        folder={folder}
        requestCanEdit={requestCanEdit}
        newItemIds={newItemIds}
        onEditItem={onEditItem}
        onDeleteItem={onDeleteItem}
        onViewFullRecord={onViewFullRecord}
        onRemoveItemFromFolder={onRemoveItemFromFolder}
        onMoveItemInFolder={onMoveItemInFolder}
        itemControlStates={itemControlStates}
        itemPositionById={itemPositionById}
        isDragDisabled={isDragDisabled}
        canDrop={canDrop}
      />
    </Card>
  );
};
