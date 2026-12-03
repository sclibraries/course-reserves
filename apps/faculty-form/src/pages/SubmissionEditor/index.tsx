import React from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { useSubmissionEditor } from '@/hooks/useSubmissionEditor';
import { useSubmissionEditorActions } from '@/hooks/useSubmissionEditorActions';
import { useItemMessage } from '@/hooks/useItemMessage';
import { usePreviousCourseDetection } from '@/hooks/usePreviousCourseDetection';
import { useOrganizedContent, useFilteredContent } from '@/hooks/useContentOrganization';
import { useSubmissionEditorDrafts } from '@/hooks/useSubmissionEditorDrafts';
import { useSubmittedEditSession } from '@/hooks/useSubmittedEditSession';
import { useSubmissionLock } from '@/hooks/useSubmissionLock';
import { hasLocalMaterialEdits } from '@/store/reserve/submissionRefetchMerge';
import { SubmissionLockBanner } from '@/components/SubmissionLockBanner';
import { useReserveStore } from '@/store/useReserveStore';
import { EMPTY_ADDED_MATERIALS, useAddedMaterialsVisitStore } from '@/store/addedMaterialsVisitStore';
import { useUnsavedChangesWarning } from '@/hooks/useUnsavedChangesWarning';
import type { CourseReserve } from '@/store/courseReservesStore';
import { createFolderHandlers, createCourseHandlers } from '@/handlers/folderHandlers';
import { createDragHandlers } from '@/handlers/dragHandlers';
import { createSubmissionHandlers } from '@/handlers/submissionHandlers';
import { ItemModal } from '@/components/ItemModal';
import { CourseModal } from '@/components/CourseModal';
import CorrectionRequiredDialog from '@/components/Communications/CorrectionRequiredDialog';
import SubmissionEditorContext from './SubmissionEditorContext';
import StickyStack from './StickyStack';
import ContentList from './ContentList';
import SubmitDialog from './SubmitDialog';
import { DraftConflictNotice } from '@/components/SubmissionEditor/DraftConflictNotice';
import AddMaterialsPage from '../AddMaterials/AddMaterialsPage';
import CourseTitleRow from './CourseTitleRow';

const SubmissionEditor = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const submitButtonRef = React.useRef<HTMLButtonElement>(null);
  const isAddMaterialsPage = location.pathname.includes('/edit/add');
  const {
    id, reserve, user,
    modalOpen, setModalOpen, editingItem, setEditingItem,
    showSubmitDialog, setShowSubmitDialog,
    emailConfirmation, setEmailConfirmation,
    courseModalOpen, setCourseModalOpen,
    searchQuery, setSearchQuery, isSearching,
    toggleFolder,
  } = useSubmissionEditor();
  const submittedEdit = useSubmittedEditSession(id, reserve);

  const firstName = user?.full_name?.split(' ')[0] || '';
  const previousCourseDetection = usePreviousCourseDetection(id, reserve?.courseCode, reserve?.items.length ?? 0, reserve?.folders.length ?? 0, firstName);


  const [hasRemoteItemsChanged, setHasRemoteItemsChanged] = React.useState(false);
  const serverReserveSnapshotRef = React.useRef<CourseReserve | undefined>(undefined);
  React.useEffect(() => {
    if (!serverReserveSnapshotRef.current && reserve?.status === 'draft') {
      serverReserveSnapshotRef.current = reserve;
    }
  }, [reserve]);
  const refetchSubmission = React.useCallback(() => {
    if (id) {
      const options = submittedEdit.isServerSubmission
        ? { onRemoteItemsChanged: setHasRemoteItemsChanged }
        : {
          previousServerReserve: serverReserveSnapshotRef.current,
          onServerReserveFetched: (serverReserve: CourseReserve) => { serverReserveSnapshotRef.current = serverReserve; },
          onRemoteItemsChanged: setHasRemoteItemsChanged,
        };
      void useReserveStore.getState().fetchSubmissionDetails(id, true, options);
    }
  }, [id, submittedEdit.isServerSubmission]);
  const { isReadOnly: isLockedReadOnly, lockInfo } = useSubmissionLock(reserve, { onRefocus: refetchSubmission });
  const isReadOnly = isLockedReadOnly || submittedEdit.isReadOnly;
  const submitted = submittedEdit.isServerSubmission;
  const requestCanEdit = !isReadOnly;
  const handleItemMessage = useItemMessage(reserve?.submissionUuid ?? id);

  const draftSync = useSubmissionEditorDrafts(id, reserve, !!user, isReadOnly, navigate);
  const {
    saveDraft, ensureServerUuid, markChanged, lastSaveTime, saveError,
    hasUnsavedChanges: hasDraftUnsavedChanges, isSaving,
    saveStatus, hasConflict, loadLatestVersion,
  } = draftSync;
  const hasUnsavedChanges = submittedEdit.isServerSubmission
    ? submittedEdit.isDirty
    : hasDraftUnsavedChanges;
  const addedMaterials = useAddedMaterialsVisitStore((state) => state.itemsByReserve[id || ''] || EMPTY_ADDED_MATERIALS);
  const requestedFolderId = new URLSearchParams(location.search).get('folder');
  const defaultFolderId = isAddMaterialsPage && reserve?.folders.some((folder) => folder.id === requestedFolderId)
    ? requestedFolderId || undefined
    : undefined;
  const editorActions = useSubmissionEditorActions({
    reserveId: id || '',
    isReadOnly,
    isSearching,
    isAddMaterialsPage,
    defaultFolderId,
    editingItem,
    setEditingItem,
    setModalOpen,
    markChanged,
  });
  const { itemHandlers, handleSaveItem, undoAddedMaterial } = editorActions;
  const hasLocalEdits = submittedEdit.isServerSubmission
    ? submittedEdit.isDirty
    : hasLocalMaterialEdits(reserve, serverReserveSnapshotRef.current);

  useUnsavedChangesWarning(true, hasUnsavedChanges);
  const organizedContent = useOrganizedContent(reserve);
  const filteredContent = useFilteredContent(organizedContent, searchQuery);

  if (!reserve) {
    return (
      <div className="min-h-screen bg-background flex items-center justify-center">
        <div className="text-center">
          <h1 className="text-2xl font-bold mb-2">Course Reserve Not Found</h1>
          <Button onClick={() => navigate('/')}>Return to Dashboard</Button>
        </div>
      </div>
    );
  }

  if (reserve.access === 'proxy' && reserve.proxyCanEdit === false) {
    return <Navigate to={`/submission/${id}`} replace />;
  }

  const folderHandlers = createFolderHandlers(id!, reserve.folders, editorActions.wrappedCreateFolder, editorActions.wrappedUpdateFolder, editorActions.wrappedDeleteFolder, toggleFolder);
  const courseHandlers = createCourseHandlers(id!, editorActions.wrappedUpdateReserve, setCourseModalOpen, submitted, requestCanEdit);
  const dragHandlers = createDragHandlers(id!, editorActions.wrappedMoveTo, isSearching);
  const submissionHandlers = createSubmissionHandlers(navigate, reserve, organizedContent, setShowSubmitDialog, draftSync);
  const ctxValue = {
    id: id!, reserve, isEditingSubmission: submittedEdit.isServerSubmission,
    hasPreviousOffering: previousCourseDetection.hasExactMatchCourses,
    isReadOnly, lockInfo,
    submittedEditNotice: submittedEdit.hasOldCopyNotice,
    submittedEditLoadError: submittedEdit.loadError,
    retrySubmittedEditLoad: submittedEdit.retry,
    saveDraft, ensureServerUuid, isSaving, hasUnsavedChanges, lastSaveTime, saveError,
    saveStatus, sendItemMessage: handleItemMessage,
    itemHandlers, folderHandlers, courseHandlers, dragHandlers, submissionHandlers, submitButtonRef,
    markChanged,
    removeItemFromFolder: editorActions.wrappedRemoveItemFromFolder,
    moveItemInFolder: editorActions.wrappedMoveItemInFolder,
    addItemToFolder: editorActions.wrappedAddItemToFolder,
    moveFolderPosition: editorActions.wrappedMoveFolderPosition,
    user, addItem: editorActions.addItem, createFolder: editorActions.wrappedCreateFolder,
    addedMaterials, undoAddedMaterial,
  };

  return (
    <SubmissionEditorContext.Provider value={ctxValue}>
      <div className="min-h-screen bg-background">
        <StickyStack />
        {isAddMaterialsPage ? (
          <main className="container mx-auto px-4 sm:px-6 lg:px-8 py-8">
            {isReadOnly && lockInfo && (
              <div className="mb-6">
                <SubmissionLockBanner lockInfo={lockInfo} onRefresh={refetchSubmission} onBack={() => navigate(`/submission/${id}`)} />
              </div>
            )}
            <AddMaterialsPage />
          </main>
        ) : (
        <main className="container mx-auto px-4 sm:px-6 lg:px-8 py-8">
          <CourseTitleRow
            courseCode={reserve.courseCode}
            courseTitle={reserve.courseTitle}
            section={reserve.section}
            term={reserve.term}
            isReadOnly={isReadOnly}
            onEditCourse={courseHandlers.handleEditCourse}
          />
          {hasRemoteItemsChanged && (
            <div role="status" className="mb-4 rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
              This submission was updated elsewhere. Your unsaved changes are kept.
            </div>
          )}
          <DraftConflictNotice visible={hasConflict} onLoadLatest={loadLatestVersion} />
          {isReadOnly && lockInfo && (
            <div className="mb-6">
              <SubmissionLockBanner lockInfo={lockInfo} onRefresh={refetchSubmission} onBack={() => navigate('/')} />
              {hasLocalEdits && (
                <p role="status" className="mt-3 text-sm text-amber-900">
                  Your unsaved changes could not be saved because library staff are working on this submission.
                </p>
              )}
            </div>
          )}
          <fieldset disabled={isReadOnly} className="space-y-6 border-0 p-0 m-0 min-w-0 disabled:opacity-70">
            <ContentList
              organizedContent={organizedContent}
              filteredContent={filteredContent}
              searchQuery={searchQuery}
              setSearchQuery={setSearchQuery}
              isSearching={isSearching}
            />
          </fieldset>
        </main>
        )}
        <ItemModal open={modalOpen} onOpenChange={setModalOpen} onSave={handleSaveItem} initialData={editingItem} showSuccessToast={!isAddMaterialsPage} submitted={submitted} />
        <SubmitDialog showSubmitDialog={showSubmitDialog} setShowSubmitDialog={setShowSubmitDialog} emailConfirmation={emailConfirmation} setEmailConfirmation={setEmailConfirmation} />
        <CourseModal open={courseModalOpen} onOpenChange={setCourseModalOpen} onSave={courseHandlers.handleSaveCourse} initialData={{ courseCode: reserve.courseCode, courseTitle: reserve.courseTitle, section: reserve.section, instructors: reserve.instructors, term: reserve.term }} isEditing={true} submitted={submitted} />
        <CorrectionRequiredDialog />
      </div>
    </SubmissionEditorContext.Provider>
  );
};

export default SubmissionEditor;
