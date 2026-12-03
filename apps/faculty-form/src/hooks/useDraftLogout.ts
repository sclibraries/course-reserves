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
      const reserves = useReserveStore.getState().reserves;
      const reserveIds = Object.keys(draftStore.hasUnsavedChanges)
        .filter((id) => draftStore.hasUnsavedChanges[id]);
      const submittedByUuid = new Map<string, CourseReserve>();
      for (const reserve of reserves) {
        if (reserve.status === 'draft') continue;
        submittedByUuid.set(reserve.id, reserve);
        if (reserve.submissionUuid) submittedByUuid.set(reserve.submissionUuid, reserve);
      }
      const pendingSubmitted = reserves.filter((reserve) => {
        if (reserve.status === 'draft') return false;
        const status = getSubmittedEditStatus(reserve);
        return status.kind === 'tracked' && status.isDirty;
      });
      const pendingSubmittedIds = new Set(pendingSubmitted.map((reserve) => reserve.id));
      let draftFailure: ReturnType<typeof getSafeErrorFeedback> | undefined;

      for (const reserveId of reserveIds) {
        const reserve = useReserveStore.getState().getReserveById(reserveId);
        if (!reserve) continue;
        const associatedSubmitted = reserve.status === 'draft' && reserve.submissionUuid
          ? submittedByUuid.get(reserve.submissionUuid)
          : undefined;
        const submitted = associatedSubmitted ?? (reserve.status === 'draft' ? undefined : reserve);
        if (submitted) {
          if (!pendingSubmittedIds.has(submitted.id)) draftStore.markAsSaved(reserveId);
          continue;
        }

        try {
          const result = await syncDraft(reserve, buildSubmissionPayload(reserve));
          if (result.existing) throw new Error('A server draft already exists for this course');
          useReserveStore.getState().updateReserve(reserveId, {
            submissionUuid: result.submission_uuid,
            draftVersion: result.draft_version,
          });
          draftStore.setLastSaveTime(reserveId, new Date());
          draftStore.markAsSaved(reserveId);
        } catch (error) {
          console.error('Failed to save a draft before logout');
          draftFailure ??= getSafeErrorFeedback(error, "Couldn't save your drafts");
        }
      }

      if (draftFailure || pendingSubmitted.length) {
        const courseNames = pendingSubmitted.map(({ courseCode, courseTitle }) => `${courseCode} — ${courseTitle}`);
        const instruction = pendingSubmitted.length === 1
          ? 'Open it and save your changes, or undo them, before signing out.'
          : 'Open each request and save your changes, or undo them, before signing out.';
        const submittedMessage = pendingSubmitted.length
          ? `Unsaved submitted changes for ${courseNames.join('; ')}. ${instruction}`
          : undefined;
        const message = [draftFailure?.message, submittedMessage]
          .filter((part): part is string => Boolean(part))
          .join(' ');
        notify.error(message, { reference: draftFailure?.reference });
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
