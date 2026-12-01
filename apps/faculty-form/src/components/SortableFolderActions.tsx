import { useEffect, useRef, useState } from 'react';
import { ArrowDown, ArrowUp, Check, Edit2, Trash2, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { CourseFolder } from '../store/courseReservesStore';

interface SortableFolderActionsProps {
  folder: CourseFolder;
  changeRefusal?: string;
  addMaterialsRefusal?: string;
  canMoveUp: boolean;
  canMoveDown: boolean;
  onAddMaterials?: (folderId: string) => void;
  onMoveUp: () => void;
  onMoveDown: () => void;
  onUpdateFolder: (folderId: string, updates: Partial<Pick<CourseFolder, 'title' | 'description' | 'isOpen'>>) => void;
  onDeleteFolder: (folderId: string) => void;
}

export function SortableFolderActions({
  folder,
  changeRefusal,
  addMaterialsRefusal,
  canMoveUp,
  canMoveDown,
  onAddMaterials,
  onMoveUp,
  onMoveDown,
  onUpdateFolder,
  onDeleteFolder,
}: SortableFolderActionsProps) {
  const [isEditingTitle, setIsEditingTitle] = useState(false);
  const [editingTitle, setEditingTitle] = useState(folder.title);
  const inputRef = useRef<HTMLInputElement>(null);
  const editButtonRef = useRef<HTMLButtonElement>(null);
  const restoreFocusRef = useRef(false);
  const reasonId = `${folder.id}-change-reason`;

  useEffect(() => {
    if (isEditingTitle) inputRef.current?.focus();
    else if (restoreFocusRef.current) editButtonRef.current?.focus();
    restoreFocusRef.current = false;
  }, [isEditingTitle]);

  const handleSaveTitle = (restoreFocus = true) => {
    if (!changeRefusal && editingTitle.trim() && editingTitle !== folder.title) {
      onUpdateFolder(folder.id, { title: editingTitle.trim() });
    } else {
      setEditingTitle(folder.title);
    }
    restoreFocusRef.current = restoreFocus;
    setIsEditingTitle(false);
  };

  const handleCancelEdit = () => {
    setEditingTitle(folder.title);
    restoreFocusRef.current = true;
    setIsEditingTitle(false);
  };

  return (
    <div className="flex min-w-0 flex-wrap items-center gap-1 sm:flex-nowrap">
      {onAddMaterials && (
        <Button
          variant="outline"
          size="sm"
          className="h-7 px-2 text-xs"
          aria-disabled={Boolean(addMaterialsRefusal)}
          aria-describedby={addMaterialsRefusal ? reasonId : undefined}
          onClick={(event) => {
            event.stopPropagation();
            if (!addMaterialsRefusal) onAddMaterials(folder.id);
          }}
        >
          Add materials
        </Button>
      )}
      <Button
        variant="ghost"
        size="sm"
        className="h-7 w-7 p-0 disabled:opacity-40"
        onClick={(event) => { event.stopPropagation(); onMoveUp(); }}
        disabled={!canMoveUp}
        aria-label="Move folder up"
        title="Move folder up"
      >
        <ArrowUp className="h-3 w-3" />
      </Button>
      <Button
        variant="ghost"
        size="sm"
        className="h-7 w-7 p-0 disabled:opacity-40"
        onClick={(event) => { event.stopPropagation(); onMoveDown(); }}
        disabled={!canMoveDown}
        aria-label="Move folder down"
        title="Move folder down"
      >
        <ArrowDown className="h-3 w-3" />
      </Button>

      <Button
        ref={editButtonRef}
        variant="ghost"
        size="sm"
        className="h-7 w-7 p-0"
        onClick={(event) => {
          event.stopPropagation();
          if (!changeRefusal) setIsEditingTitle(true);
        }}
        aria-label="Edit folder name"
        aria-disabled={Boolean(changeRefusal)}
        aria-describedby={changeRefusal ? reasonId : undefined}
        title="Edit folder name"
      >
        <Edit2 className="h-3 w-3" />
      </Button>

      {isEditingTitle && (
        <form
          className="flex items-center gap-2"
          onSubmit={(event) => {
            event.preventDefault();
            handleSaveTitle();
          }}
          onBlur={(event) => {
            if (!event.currentTarget.contains(event.relatedTarget as Node | null)) handleSaveTitle(false);
          }}
        >
          <Input
            ref={inputRef}
            aria-label="Folder name"
            value={editingTitle}
            onChange={(event) => setEditingTitle(event.target.value)}
            className="h-6 w-40 text-sm font-medium"
            onKeyDown={(event) => {
              if (event.key === 'Escape') handleCancelEdit();
            }}
          />
          <Button type="submit" size="sm" variant="ghost" className="h-6 w-6 p-0" aria-label="Save folder name">
            <Check className="h-3 w-3" />
          </Button>
          <Button type="button" size="sm" variant="ghost" className="h-6 w-6 p-0" onClick={handleCancelEdit} aria-label="Cancel folder name edit">
            <X className="h-3 w-3" />
          </Button>
        </form>
      )}

      <Button
        variant="ghost"
        size="sm"
        className="h-7 w-7 p-0 text-destructive hover:text-destructive hover:bg-destructive/10"
        onClick={(event) => {
          event.stopPropagation();
          if (!changeRefusal && confirm(`Delete folder "${folder.title}" and move all items out of the folder?`)) {
            onDeleteFolder(folder.id);
          }
        }}
        aria-label="Delete folder"
        aria-disabled={Boolean(changeRefusal)}
        aria-describedby={changeRefusal ? reasonId : undefined}
        title="Delete folder"
      >
        <Trash2 className="h-3 w-3" />
      </Button>
      {changeRefusal && (
        <p id={reasonId} className="w-full min-w-0 break-words text-xs text-muted-foreground">
          {changeRefusal}
        </p>
      )}
    </div>
  );
}
