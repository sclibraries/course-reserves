import { useCallback, useState } from 'react';
import { getSafeErrorFeedback, notify } from '@/services/notify';
import { buildSubmissionPayload } from '@/handlers/submissionPayload';
import { syncDraft } from '@/services/api/facultyDraftApi';
import { useDraftStore } from '@/store/draftStore';
import { getSubmittedEditStatus } from '@/store/reserve/submittedEditSession';
import type { CourseReserve } from '@/store/reserve/types';
import { useReserveStore } from '@/store/useReserveStore';

export function useDraftLogout(onLogout: () => void) {
  const [isSaving, setIsSaving] = useState(false);

  const saveAndLogout = useCallback(async () => {
    setIsSaving(true);
    try {
      const draftStore = useDraftStore.getState();
      const reserveIds = Object.keys(draftStore.hasUnsavedChanges)
        .filter((id) => draftStore.hasUnsavedChanges[id]);
      let reserveWithUnsavedSubmittedChanges: CourseReserve | undefined;

      for (const reserveId of reserveIds) {
        const reserve = useReserveStore.getState().getReserveById(reserveId);
        if (!reserve) continue;
        if (reserve.status !== 'draft') {
          const editStatus = getSubmittedEditStatus(reserve);
          if (editStatus.kind === 'tracked' && editStatus.isDirty) {
            reserveWithUnsavedSubmittedChanges ??= reserve;
          } else {
            draftStore.markAsSaved(reserveId);
          }
          continue;
        }

        const result = await syncDraft(reserve, buildSubmissionPayload(reserve));
        if (result.existing) throw new Error('A server draft already exists for this course');
        useReserveStore.getState().updateReserve(reserveId, {
          submissionUuid: result.submission_uuid,
          draftVersion: result.draft_version,
        });
        draftStore.setLastSaveTime(reserveId, new Date());
        draftStore.markAsSaved(reserveId);
      }

      if (reserveWithUnsavedSubmittedChanges) {
        notify.error(`${reserveWithUnsavedSubmittedChanges.courseCode} — ${reserveWithUnsavedSubmittedChanges.courseTitle}: Open it and save your changes, or undo them, before signing out.`);
        return;
      }

      notify.success('All changes saved');
      onLogout();
    } catch (error) {
      console.error('Failed to save drafts before logout:', error);
      const feedback = getSafeErrorFeedback(error, "Couldn't save your drafts");
      notify.error(feedback.message, { reference: feedback.reference });
    } finally {
      setIsSaving(false);
    }
  }, [onLogout]);

  return { isSaving, handleSaveAndLogout: saveAndLogout };
}
