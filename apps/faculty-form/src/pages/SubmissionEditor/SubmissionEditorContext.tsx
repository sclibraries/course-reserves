import { createContext, useContext } from 'react';
import type { RefObject } from 'react';
import type { CourseReserve, CourseItem } from '@/store/courseReservesStore';
import type { AddMaterialOptions } from '@/handlers/addMaterialHandler';
import type { LockInfo } from '@/hooks/useSubmissionLock';
import type { AddedMaterialVisitItem } from '@/store/addedMaterialsVisitStore';
import type { CreateMessageRequest } from '@/services/api/communications';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type AnyHandlers = Record<string, (...args: any[]) => any>;

export interface SubmissionEditorContextValue {
  id: string;
  reserve: CourseReserve;
  isEditingSubmission: boolean;
  hasPreviousOffering: boolean;
  // Lock / read-only state
  isReadOnly: boolean;
  lockInfo: LockInfo | null;
  submittedEditNotice?: boolean;
  submittedEditLoadError?: boolean;
  retrySubmittedEditLoad?: () => void;
  // Draft saving
  saveDraft: () => Promise<boolean>;
  ensureServerUuid: () => Promise<string | undefined>;
  isSaving: boolean;
  saveStatus?: 'idle' | 'saving' | 'saved' | 'retrying' | 'conflict' | 'error';
  hasUnsavedChanges: boolean;
  lastSaveTime: Date | null;
  saveError: string | null;
  sendItemMessage: (data: CreateMessageRequest) => Promise<void>;
  // Handlers
  itemHandlers: AnyHandlers;
  folderHandlers: AnyHandlers;
  courseHandlers: AnyHandlers;
  dragHandlers: AnyHandlers;
  submissionHandlers: AnyHandlers;
  submitButtonRef: RefObject<HTMLButtonElement>;
  backButtonRef: RefObject<HTMLButtonElement>;
  // Wrapped actions that trigger markChanged
  markChanged: () => void;
  removeItemFromFolder: (reserveId: string, itemId: string) => boolean;
  moveItemInFolder: (reserveId: string, folderId: string, itemId: string, direction: 'up' | 'down') => boolean;
  addItemToFolder: (reserveId: string, folderId: string, itemId: string) => boolean;
  moveFolderPosition: (reserveId: string, folderId: string, direction: 'up' | 'down') => boolean;
  user: { full_name?: string } | null;
  addItem: (reserveId: string, item: Partial<CourseItem>, options?: AddMaterialOptions) => CourseItem | false;
  createFolder: (reserveId: string, title: string) => string;
  addedMaterials: AddedMaterialVisitItem[];
  undoAddedMaterial: (itemId: string) => boolean;
}

const SubmissionEditorContext = createContext<SubmissionEditorContextValue | null>(null);

export function useSubmissionEditorContext() {
  const ctx = useContext(SubmissionEditorContext);
  if (!ctx) throw new Error('useSubmissionEditorContext must be used inside SubmissionEditor');
  return ctx;
}

export default SubmissionEditorContext;
