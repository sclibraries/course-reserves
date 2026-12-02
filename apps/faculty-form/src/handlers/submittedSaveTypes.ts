export type SubmittedSaveItemKind = 'new' | 'reuse';
export type SubmittedSaveMaterialType = 'book' | 'ebook' | 'article' | 'chapter' | 'video' | 'website' | 'other';
export type SubmittedSavePriority = 'high' | 'medium' | 'low';
export type SubmittedSaveClientReference = { client_key: string };
export type SubmittedSaveFolderReference = { id: number } | SubmittedSaveClientReference | null;
export type SubmittedSaveItemReference = { kind: SubmittedSaveItemKind; id: number };
export type SubmittedSaveItemOrderReference = SubmittedSaveItemReference | SubmittedSaveClientReference;
export type SubmittedSaveFolderOrderReference = Exclude<SubmittedSaveFolderReference, null>;
export type SubmittedSaveItemOrderEntry = { item: SubmittedSaveItemOrderReference };
export type SubmittedSaveRootOrderEntry = SubmittedSaveItemOrderEntry | { folder: SubmittedSaveFolderOrderReference };

export type SubmittedSaveLocation = {
  id: string | null;
  name: string | null;
  code: string | null;
};

export type SubmittedSaveEds = {
  dbId: string | null;
  an: string | null;
  plink: string | null;
};

export type SubmittedSaveEditableItemFields = {
  title: string;
  material_type: SubmittedSaveMaterialType;
  authors?: string | null;
  publisher?: string | null;
  publicationYear?: string | null;
  isbn?: string | null;
  issn?: string | null;
  doi?: string | null;
  edition?: string | null;
  oclcNumber?: string | null;
  journalTitle?: string | null;
  volume?: string | null;
  issue?: string | null;
  pages?: string | null;
  url?: string | null;
  displayStartDate?: string | null;
  displayEndDate?: string | null;
  assignedPages?: string | null;
  faculty_notes?: string | null;
};

export type SubmittedSaveItemChanges = Partial<SubmittedSaveEditableItemFields>;

export type SubmittedSaveCreateItemData = SubmittedSaveEditableItemFields & {
  is_reuse?: boolean;
  priority?: SubmittedSavePriority;
  barcode?: string | null;
  call_number?: string | null;
  source_resource_id?: string | null;
  source_folio_instance_id?: string | null;
  instance_id?: string | null;
  instance_hrid?: string | null;
  holdings_id?: string | null;
  chapter_title?: string | null;
  copy?: string | null;
  temporary_location_id?: string | null;
  permanent_location_id?: string | null;
  eds?: SubmittedSaveEds | null;
  temporary_location?: SubmittedSaveLocation | null;
  permanent_location?: SubmittedSaveLocation | null;
};

export type SubmittedSaveHeaderChanges = SubmittedSaveSubmission;

export type SubmittedSaveSubmission = {
  course_title?: string;
  submission_notes?: string | null;
  needed_by_date?: string | null;
};

export type SubmittedSaveOperation =
  | {
      op: 'create_item';
      client_key: string;
      folder: SubmittedSaveFolderReference;
      data: SubmittedSaveCreateItemData;
    }
  | { op: 'change_item'; kind: SubmittedSaveItemKind; id: number; changes: SubmittedSaveItemChanges }
  | { op: 'move_item'; kind: SubmittedSaveItemKind; id: number; to_folder: SubmittedSaveFolderReference }
  | { op: 'delete_item'; kind: SubmittedSaveItemKind; id: number }
  | { op: 'create_folder'; client_key: string; name: string }
  | { op: 'rename_folder'; id: number; name: string }
  | { op: 'delete_folder'; id: number }
  | {
      op: 'reorder_folder';
      folder: SubmittedSaveFolderOrderReference;
      order: SubmittedSaveItemOrderEntry[];
    }
  | { op: 'reorder_root'; order: SubmittedSaveRootOrderEntry[] };

export type SubmittedSavePayload = {
  format: 'faculty-save-operations-v1';
  submission?: SubmittedSaveSubmission;
  operations: SubmittedSaveOperation[];
};

export type SubmittedSaveItemConflict = {
  kind: SubmittedSaveItemKind;
  id: number;
  title: string;
  lock: string | null;
};

export type SubmittedSaveLockedItemConflict = SubmittedSaveItemConflict & {
  reason: 'edit' | 'delete' | 'move';
};

export type SubmittedSaveFolderConflict = {
  folder_id: number;
  name: string;
  reason: 'folder_rename' | 'folder_delete';
  items: SubmittedSaveItemConflict[];
};

export type SubmittedSaveItemLocked = {
  error_code: 'item_locked';
  message: string;
  reference: string;
  conflicts: SubmittedSaveLockedItemConflict[];
  folder_conflicts: SubmittedSaveFolderConflict[];
};

export type SubmittedSaveOrderStale = {
  error_code: 'order_stale';
  message: string;
  reference: string;
};

export type SubmittedSaveConflict = SubmittedSaveItemLocked | SubmittedSaveOrderStale;
