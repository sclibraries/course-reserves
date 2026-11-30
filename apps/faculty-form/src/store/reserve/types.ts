import type { StateCreator } from 'zustand';
import type { SUBMITTED_EDITABLE_ITEM_FIELDS } from '@/handlers/submittedSaveFields';
import type { MoveTarget } from '@/utils/listLayout';
import type { BackendSubmission } from './submissionMapping';

type SubmittedEditableItemField = keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS;

export interface FolioLocation {
  id: string;
  name: string;
  code: string;
  discoveryDisplayName?: string;
  isActive?: boolean;
  institutionId?: string;
  campusId?: string;
  libraryId?: string;
  primaryServicePoint?: string;
  servicePointIds?: string[];
}

export interface FolioCopiedItem {
  barcode?: string;
  callNumber?: string;
  copy?: string;
  instanceId?: string;
  instanceHrid?: string;
  instanceDiscoverySuppress?: boolean;
  holdingsId?: string;
  title?: string;
  contributors?: Array<{
    name: string;
    contributorTypeId?: string;
    contributorTypeText?: string;
    contributorNameTypeId?: string;
    primary?: boolean;
  }>;
  publication?: Array<{
    publisher?: string;
    place?: string;
    dateOfPublication?: string;
    role?: string;
  }>;
  temporaryLocationId?: string;
  temporaryLocationObject?: FolioLocation;
  permanentLocationId?: string;
  permanentLocationObject?: FolioLocation;
  effectiveCallNumberComponents?: {
    callNumber?: string;
  };
  [key: string]: unknown; // Allow additional properties
}

export interface CourseItem {
  id: string;
  backendItemId?: string;
  backendKind?: 'new' | 'reuse';
  isReuse?: boolean;
  lock?: {
    locked: boolean;
    kind?: string | null;
    reason?: string | null;
  };
  capabilities?: {
    edit: boolean;
    delete: boolean;
    move: boolean;
    reorder: boolean;
  };
  title: string;
  authors?: string;
  isbn?: string;
  publisher?: string;
  publicationYear?: string;
  edition?: string;
  pages?: string;
  assignedPages?: string;
  chapterTitle?: string;
  journalTitle?: string;
  volume?: string;
  issue?: string;
  doi?: string;
  issn?: string;
  oclcNumber?: string;
  eds?: {
    dbId: string;
    an: string;
    plink?: string;
  };
  url?: string;
  materialType: 'book' | 'ebook' | 'article' | 'chapter' | 'video' | 'website' | 'other';
  status: 'draft' | 'pending' | 'in-progress' | 'complete' | 'needs-review';
  notes?: string;
  libraryNotes?: string;
  folderId?: string; // If item belongs to a folder
  displayOrder?: number; // Order position from backend
  // Optional display window (ISO date strings)
  displayStartDate?: string;
  displayEndDate?: string;
  // Optional attachment metadata (no file contents stored)
  hasAttachment?: boolean;
  attachmentName?: string;
  attachmentSize?: number;
  attachmentType?: string;

  // Physical item metadata (for reuse from previous courses)
  barcode?: string; // Maps to source_barcode
  callNumber?: string; // Maps to source_call_number
  sourceResourceId?: string; // Original resource identity, distinct from FOLIO holdings
  copy?: string; // Copy number
  instanceId?: string;
  sourceFolioInstanceId?: string;
  holdingsId?: string; // Verified FOLIO holdings ID
  instanceHrid?: string; // FOLIO instance human-readable ID

  // Location information
  temporaryLocationId?: string;
  temporaryLocationObject?: FolioLocation;
  permanentLocationId?: string;
  permanentLocationObject?: FolioLocation;

  // Present for items created from the reuse picker.
  copiedItem?: FolioCopiedItem;
}

export interface CourseFolder {
  id: string;
  backendFolderId?: string; // The actual database ID from backend
  title: string;
  description?: string;
  ambiguous?: boolean;
  isOpen: boolean; // Whether folder is expanded in UI
  itemIds: string[];
}

export interface ListLayoutEntry {
  kind: 'folder' | 'item';
  id: string;
}

export interface CourseReserveItem {
  type: 'item' | 'folder';
  item?: CourseItem;
  folder?: CourseFolder;
}

export interface CourseReserve {
  id: string;
  courseCode: string;
  courseTitle: string;
  section: string;
  instructors: string;
  term: string;
  status: 'draft' | 'in-progress' | 'submitted' | 'complete';
  items: CourseItem[];
  folders: CourseFolder[];
  layout: ListLayoutEntry[];
  lastUpdated: string;
  isTestData?: boolean; // Flag to distinguish test data from user-created
  courseAssignmentId?: string; // Link to course assignment (if created from assignment)
  academicPeriod?: string | null; // ITS roster period used to start this reserve

  // Lock status fields from backend
  assigneeStaffUserId?: string | null; // Staff member assigned (locks the course for editing)
  isLocked?: boolean; // Computed flag - true if assigneeStaffUserId is set
  lockedAt?: string | null; // ISO timestamp when locked
  lockedBy?: string | null; // Staff name who locked it
  lockReason?: string | null; // Reason for locking
  canEdit?: boolean; // Backend flag indicating if current user can edit
  access?: 'owner' | 'proxy' | 'co_instructor';
  proxyCanEdit?: boolean;

  // Submission fields
  submissionUuid?: string;
  draftVersion?: number;
  submissionNotes?: string | null; // Faculty notes about the submission
  neededByDate?: string | null; // ISO date string when materials are needed
  submittedBaseline?: SubmittedBaseline;
}

export interface SubmittedBaseline {
  readonly version: 1;
  readonly submissionUuid: string;
  readonly courseTitle: string;
  readonly submissionNotes?: string | null;
  readonly neededByDate?: string | null;
  readonly items: readonly SubmittedBaselineItem[];
  readonly folders: readonly SubmittedBaselineFolder[];
  readonly layout: readonly SubmittedBaselineLayoutEntry[];
}

export type SubmittedBaselineItem = Readonly<Pick<
  CourseItem,
  | SubmittedEditableItemField
  | 'id'
  | 'backendItemId'
  | 'backendKind'
>> & {
  readonly identity: string;
  readonly container: string | null;
};

export interface SubmittedBaselineFolder {
  readonly identity: string;
  readonly id: string;
  readonly backendFolderId?: string;
  readonly title: string;
  readonly itemIds: readonly string[];
}

export type SubmittedBaselineLayoutEntry = Readonly<ListLayoutEntry>;

export interface CourseReservesState {
  // Data
  reserves: CourseReserve[];
  ownerUsername: string | null;
  _initialized: boolean;
  loading: boolean;
  error: string | null;
  pollingInterval: NodeJS.Timeout | null; // For auto-refresh

  // Actions
  initialize: () => void; // Initialize with test data if needed
  fetchSubmissions: (silent?: boolean) => Promise<void>; // Fetch submissions from backend
  fetchSubmissionDetails: (
    submissionId: string,
    silent?: boolean,
    refetchOptions?: SubmissionRefetchOptions
  ) => Promise<CourseReserve | null>; // Fetch single submission with materials
  adoptSavedSubmission: (reserveId: string, response: BackendSubmission) => void;
  deleteSubmission: (submissionId: string) => Promise<boolean>; // Delete a submission via API (only if not locked)
  applyLockState: (submissionId: string, lockData: { locked_by?: string | null; locked_at?: string | null; lock_reason?: string | null }) => void;
  startPolling: (intervalMs?: number) => void; // Start auto-refresh polling
  stopPolling: () => void; // Stop auto-refresh polling
  clearAllData: () => void; // Clear all reserves (for logout)
  addReserve: (reserve: Omit<CourseReserve, 'id' | 'lastUpdated' | 'layout'> & { layout?: ListLayoutEntry[] }) => string;
  findReserveByAssignmentId: (courseAssignmentId: string) => CourseReserve | undefined; // Find reserve by course assignment ID
  updateReserve: (id: string, updates: Partial<CourseReserve>) => void;
  deleteReserve: (id: string) => void;

  // Item actions
  addItem: (reserveId: string, item: Omit<CourseItem, 'id'>) => CourseItem | false;
  updateItem: (reserveId: string, itemId: string, updates: Partial<CourseItem>) => void;
  deleteItem: (reserveId: string, itemId: string) => void;
  moveItemInList: (reserveId: string, itemId: string, direction: 'up' | 'down') => boolean;
  moveTo: (reserveId: string, id: string, target: MoveTarget) => void;

  // Folder actions
  createFolder: (reserveId: string, title: string, description?: string) => string;
  updateFolder: (reserveId: string, folderId: string, updates: Partial<Pick<CourseFolder, 'title' | 'description' | 'isOpen'>>) => void;
  deleteFolder: (reserveId: string, folderId: string) => void;
  addItemToFolder: (reserveId: string, folderId: string, itemId: string) => void;
  removeItemFromFolder: (reserveId: string, itemId: string) => void;
  toggleFolder: (reserveId: string, folderId: string) => void;
  moveItemInFolder: (reserveId: string, folderId: string, itemId: string, direction: 'up' | 'down') => void;
  moveFolderToPosition: (reserveId: string, folderId: string, targetContentId: string) => void;
  moveFolderPosition: (reserveId: string, folderId: string, direction: 'up' | 'down') => void;

  // Utility actions
  getReserveById: (id: string) => CourseReserve | undefined;
  getUserReserves: () => CourseReserve[]; // Only user-created reserves
  getTestReserves: () => CourseReserve[]; // Only test data
  cloneReserve: (id: string, newCourseData: { courseCode: string; courseTitle: string; section: string; instructors: string; term: string }) => string;
  clearDuplicates: () => void; // Helper to remove duplicates

  // Stats helpers
  getReserveStats: (id: string) => {
    totalItems: number;
    completeItems: number;
    inProgressItems: number;
    needsReviewItems: number;
    draftItems: number;
  };
}

export interface SubmissionRefetchOptions {
  previousServerReserve?: CourseReserve;
  onServerReserveFetched?: (reserve: CourseReserve) => void;
  onRemoteItemsChanged?: (changed: boolean) => void;
}

export type ReserveSlice<Keys extends keyof CourseReservesState> = StateCreator<
  CourseReservesState,
  [],
  [],
  Pick<CourseReservesState, Keys>
>;
