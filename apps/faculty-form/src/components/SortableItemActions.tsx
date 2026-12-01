import { ArrowDown, ArrowUp, Edit2, FolderMinus, FolderPlus } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { DeleteItemDialog } from './DeleteItemDialog';
import type { CourseItem, CourseFolder } from '../store/courseReservesStore';
import type { DiscoveryRecordReference } from '@/hooks/useOpenDiscoveryRecord';
import { REQUEST_EDIT_ERROR, type ItemControlState } from '@/utils/submittedLayoutChecks';

interface SortableItemActionsProps {
  item: CourseItem;
  requestCanEdit: boolean;
  controlState: ItemControlState;
  canEdit: boolean;
  canDelete: boolean;
  onEdit: (item: CourseItem) => void;
  onDelete?: (itemId: string) => void;
  onViewFullRecord?: (record: DiscoveryRecordReference) => void;
  onMoveUp?: () => void;
  onMoveDown?: () => void;
  isMoveUpDisabled: boolean;
  isMoveDownDisabled: boolean;
  availableFolders: CourseFolder[];
  onAddToFolder?: (itemId: string, folderId: string) => void;
  onRemoveFromFolder?: (itemId: string) => void;
}

export function SortableItemActions({
  item,
  requestCanEdit,
  controlState,
  canEdit,
  canDelete,
  onEdit,
  onDelete,
  onViewFullRecord,
  onMoveUp,
  onMoveDown,
  isMoveUpDisabled,
  isMoveDownDisabled,
  availableFolders,
  onAddToFolder,
  onRemoveFromFolder,
}: SortableItemActionsProps) {
  const reasonId = `${item.id}-lock-reason`;
  const reorderReasonId = `${item.id}-reorder-only-in`;
  const edsRecord = item.eds?.dbId && item.eds.an ? item.eds : undefined;
  const addableFolders = availableFolders.filter((folder) => controlState.addFolderIds.includes(folder.id));
  const canAddToFolder = addableFolders.length > 0;
  const itemPermissionReason = requestCanEdit
    ? 'This item is restricted from editing or deletion.'
    : REQUEST_EDIT_ERROR;
  const moveReason = controlState.moveOutRefusal || item.lock?.reason || (
    !canEdit || !canDelete ? itemPermissionReason : `"${item.title}" cannot be moved to any available folder.`
  );
  const needsScreenReaderReason = !canEdit || !canDelete || Boolean(controlState.moveOutRefusal) || (
    availableFolders.length > 0 && !canAddToFolder
  );
  const moveReasonIds = [
    reasonId,
    ...(controlState.reorderOnlyIn ? [reorderReasonId] : []),
  ].join(' ');

  return (
    <div role="group" aria-label={`Actions for ${item.title}`} className="flex flex-col gap-1">
      {needsScreenReaderReason && item.lock?.kind == null && (
        <span id={reasonId} className="sr-only">
          {moveReason}
        </span>
      )}
      {edsRecord && onViewFullRecord && (
        <Button variant="link" size="sm" className="h-auto p-0" onClick={() => onViewFullRecord(edsRecord)}>
          View full record
        </Button>
      )}
      <div className="flex gap-1">
        {item.folderId ? (
          onRemoveFromFolder && (
            <Button
              variant="ghost"
              size="sm"
              className="h-7 w-7 p-0 text-orange-600 hover:bg-orange-100 hover:text-orange-700"
              onClick={() => {
                if (!controlState.moveOutRefusal) onRemoveFromFolder(item.id);
              }}
              aria-label={`Remove ${item.title} from folder`}
              aria-disabled={Boolean(controlState.moveOutRefusal)}
              aria-describedby={controlState.moveOutRefusal ? moveReasonIds : undefined}
              title="Remove from folder"
            >
              <FolderMinus className="h-3 w-3" />
            </Button>
          )
        ) : (
          availableFolders.length > 0 && onAddToFolder && (
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button
                  variant="ghost"
                  size="sm"
                  className="h-7 w-7 p-0 text-blue-600 hover:bg-blue-100 hover:text-blue-700"
                  aria-label="Add to folder"
                  aria-disabled={!canAddToFolder}
                  aria-describedby={!canAddToFolder ? moveReasonIds : undefined}
                  onPointerDown={(event) => {
                    if (!canAddToFolder) event.preventDefault();
                  }}
                  onKeyDown={(event) => {
                    if (!canAddToFolder && ['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(event.key)) {
                      event.preventDefault();
                    }
                  }}
                  onClick={(event) => {
                    if (!canAddToFolder) event.preventDefault();
                  }}
                  title="Add to folder"
                >
                  <FolderPlus className="h-3 w-3" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" className="w-48">
                {addableFolders.map((folder) => (
                  <DropdownMenuItem
                    key={folder.id}
                    onClick={() => onAddToFolder(item.id, folder.id)}
                    className="cursor-pointer"
                  >
                    {folder.title}
                  </DropdownMenuItem>
                ))}
              </DropdownMenuContent>
            </DropdownMenu>
          )
        )}
      </div>
      <div className="flex gap-1">
        {onMoveUp && (
          <Button
            variant="ghost"
            size="sm"
            className="h-7 w-7 p-0 disabled:cursor-not-allowed disabled:opacity-50"
            onClick={onMoveUp}
            disabled={isMoveUpDisabled}
            aria-label="Move up"
            aria-describedby={controlState.reorderOnlyIn ? reorderReasonId : undefined}
            title="Move up"
          >
            <ArrowUp className="h-3 w-3" />
          </Button>
        )}
        {onMoveDown && (
          <Button
            variant="ghost"
            size="sm"
            className="h-7 w-7 p-0 disabled:cursor-not-allowed disabled:opacity-50"
            onClick={onMoveDown}
            disabled={isMoveDownDisabled}
            aria-label="Move down"
            aria-describedby={controlState.reorderOnlyIn ? reorderReasonId : undefined}
            title="Move down"
          >
            <ArrowDown className="h-3 w-3" />
          </Button>
        )}
      </div>
      <Button
        variant="ghost"
        size="sm"
        className={`h-7 w-7 p-0 ${!canEdit ? 'cursor-not-allowed opacity-50' : ''}`}
        onClick={() => { if (canEdit) onEdit(item); }}
        aria-label={`Edit ${item.title}`}
        aria-disabled={!canEdit}
        aria-describedby={!canEdit ? reasonId : undefined}
        title="Edit item"
      >
        <Edit2 className="h-3 w-3" />
      </Button>
      {onDelete && (
        <DeleteItemDialog
          itemTitle={item.title}
          canDelete={canDelete}
          reasonId={reasonId}
          onDelete={() => onDelete(item.id)}
          onMoveOutOfFolder={item.folderId && onRemoveFromFolder && !controlState.moveOutRefusal
            ? () => onRemoveFromFolder(item.id)
            : undefined}
        />
      )}
    </div>
  );
}
