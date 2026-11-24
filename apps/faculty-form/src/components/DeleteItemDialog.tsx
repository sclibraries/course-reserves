import { Trash2 } from 'lucide-react';
import type { MouseEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/components/ui/alert-dialog';

interface DeleteItemDialogProps {
  itemTitle: string;
  canDelete: boolean;
  reasonId: string;
  onDelete: () => void;
  onMoveOutOfFolder?: () => void;
}

export function DeleteItemDialog({ itemTitle, canDelete, reasonId, onDelete, onMoveOutOfFolder }: DeleteItemDialogProps) {
  const guardDelete = (event: MouseEvent<HTMLButtonElement>) => {
    if (!canDelete) {
      event.preventDefault();
      event.stopPropagation();
      return;
    }
    onDelete();
  };

  return (
    <AlertDialog>
      <AlertDialogTrigger asChild>
        <Button
          variant="ghost"
          size="sm"
          className={`h-7 w-7 p-0 text-destructive hover:text-destructive hover:bg-destructive/10 ${!canDelete ? 'cursor-not-allowed opacity-50' : ''}`}
          title="Delete item"
          aria-label={`Delete ${itemTitle}`}
          aria-disabled={!canDelete}
          aria-describedby={!canDelete ? reasonId : undefined}
          onClick={(event) => {
            if (!canDelete) {
              event.preventDefault();
              event.stopPropagation();
            }
          }}
        >
          <Trash2 className="h-3 w-3" />
        </Button>
      </AlertDialogTrigger>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Delete '{itemTitle}' from your list?</AlertDialogTitle>
          <AlertDialogDescription>This action cannot be undone.</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          {onMoveOutOfFolder && (
            <AlertDialogAction
              className="bg-secondary text-secondary-foreground hover:bg-secondary/80"
              onClick={onMoveOutOfFolder}
            >
              Move out of folder
            </AlertDialogAction>
          )}
          <AlertDialogCancel>Cancel</AlertDialogCancel>
          <AlertDialogAction
            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            aria-disabled={!canDelete}
            aria-describedby={!canDelete ? reasonId : undefined}
            onClick={guardDelete}
          >
            Delete
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
