import { getSafeErrorFeedback, notify } from "@/services/notify";
import type { CourseReserve, CourseFolder, CourseItem } from "../store/courseReservesStore";
import { getAuthHeaders } from "@/store/authStore";
import { useDraftStore } from "@/store/draftStore";
import { useAddedMaterialsVisitStore } from '@/store/addedMaterialsVisitStore';
import { getSubmittedEditStatus } from '@/store/reserve/submittedEditSession';
import { isSubmissionReadOnly } from '@/hooks/useSubmissionLock';
import { saveSubmittedOperations } from '@/services/submittedOperationSave';
import { API_ENDPOINTS, DEFAULT_CONFIG } from "@/config/endpoints";
import { validateReserveForSubmission } from "@/utils/reserveValidation";
import { handleSubmitFailure } from "@/services/submissionUpdateErrors";
import { getSubmissionErrorMessage, SubmissionResponseError } from "./submissionErrorMessage";
import { buildSubmissionPayload } from './submissionPayload';
import { useReserveStore } from '@/store/useReserveStore';
import { shouldSubmitAsDraft } from './shouldSubmitAsDraft';
import { isSaveContention } from '@/services/api/facultyDraftApi';
import { SUBMITTED_SAVE_CONTENTION_MESSAGE } from '@/services/submittedOperationErrors';

type MixedContentItem = { 
  type: 'folder' | 'item'; 
  folder?: CourseFolder & { items: CourseItem[] }; 
  item?: CourseItem; 
  position: number 
};

type SubmitResult = { success: true } | { success: false; message: string };

export const createSubmissionHandlers = (
  navigate: (path: string) => void,
  reserve: CourseReserve,
  organizedContent: {
    folders: (CourseFolder & { items: CourseItem[] })[];
    ungroupedItems: CourseItem[];
    mixedContent: MixedContentItem[];
  },
  setShowSubmitDialog: (show: boolean) => void,
  draftActions?: {
    submitDraft: (emailConfirmation: boolean) => Promise<string | null>;
    hasUnsavedChanges?: boolean;
  },
) => {
  const handleSubmit = () => {
    setShowSubmitDialog(true);
  };

  const confirmSubmit = async (emailConfirmation: boolean): Promise<SubmitResult> => {
    try {
      const editStatus = getSubmittedEditStatus(reserve);
      if (editStatus.kind !== 'draft') {
        if (editStatus.kind !== 'tracked' || isSubmissionReadOnly(reserve)) {
          return { success: false, message: 'This submission is read-only.' };
        }

        const result = await saveSubmittedOperations(reserve);
        if (!result.success) return result;
        if (!result.saved) return { success: true };

        try {
          useAddedMaterialsVisitStore.getState().clear(reserve.id);
          useDraftStore.getState().deleteDraft(reserve.id);
          navigate(`/submission/${reserve.id}?refresh=true`);
        } catch (error) {
          // The server save is acknowledged and its toast shown; only local cleanup failed.
          console.error('Local cleanup failed after a saved submission:', error);
        }
        return { success: true };
      }

      const validation = validateReserveForSubmission(reserve);
      if (!validation.valid) {
        const message = validation.errors[0];
        notify.error(`Submission failed: ${message}`);
        return { success: false, message };
      }

      if (draftActions && shouldSubmitAsDraft(reserve, draftActions.hasUnsavedChanges || false)) {
        let submissionUuid: string | null;
        try {
          submissionUuid = await draftActions.submitDraft(emailConfirmation);
        } catch (error) {
          if (!isSaveContention(error)) throw error;
          const feedback = getSafeErrorFeedback(error, SUBMITTED_SAVE_CONTENTION_MESSAGE);
          notify.error(feedback.message, { reference: feedback.reference });
          return { success: false, message: feedback.message };
        }
        if (!submissionUuid) {
          const draftStore = useDraftStore.getState();
          const saveError = draftStore.getSaveError(reserve.id);
          const alreadySurfaced = !!saveError || draftStore.getSavingStatus(reserve.id) === 'error';
          const message = saveError || (alreadySurfaced
            ? 'This list was changed on another device'
            : "Couldn't submit this reserve request");
          if (!alreadySurfaced) {
            notify.error(message);
          }
          return { success: false, message };
        }
        notify.success('Submission sent');
        useDraftStore.getState().deleteDraft(reserve.id);
        if (reserve.id.startsWith('reserve-')) useReserveStore.getState().deleteReserve(reserve.id);
        navigate(`/submission/${submissionUuid}?refresh=true`);
        return { success: true };
      }

      const url = `${API_ENDPOINTS.COURSE_RESERVES.BASE_URL}${API_ENDPOINTS.COURSE_RESERVES.FACULTY_SUBMISSION_SUBMIT_COMPLETE}`;
      const payload = buildSubmissionPayload(reserve, emailConfirmation, organizedContent);

      const res = await fetch(url, {
        method: 'POST',
        ...DEFAULT_CONFIG,
        headers: {
          ...(DEFAULT_CONFIG.headers || {}),
          'Content-Type': 'application/json',
          ...getAuthHeaders(),
        },
        body: JSON.stringify(payload),
      });

      if (!res.ok) {
        const result = await handleSubmitFailure(res, reserve, getSubmissionErrorMessage);
        if (result) return { success: false, message: result };
      }

      const result = await res.json();
      const submissionUuid = result.submission.submission_uuid;

      notify.success(result?.success ? 'Submission submitted' : 'Submission sent');

      useDraftStore.getState().deleteDraft(reserve.id);
      navigate(`/submission/${submissionUuid}?refresh=true`);
      return { success: true };
    } catch (err) {
      if (err instanceof SubmissionResponseError) {
        notify.error(err.message, { reference: err.reference });
        return { success: false, message: err.message };
      }
      const feedback = getSafeErrorFeedback(err, "Couldn't submit this reserve request");
      notify.error(feedback.message, { reference: feedback.reference });
      return { success: false, message: feedback.message };
    }
  };

  return {
    handleSubmit,
    confirmSubmit,
  };
};
