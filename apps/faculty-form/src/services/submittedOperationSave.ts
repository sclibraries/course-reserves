import { getSubmittedSaveStates } from '@/store/reserve/submittedEditSession';
import { buildSubmittedSave } from '@/handlers/submittedSavePayload';
import { validateCourseInfo, validateReserveItem } from '@/utils/reserveValidation';
import { toSubmittedCalendarDate } from '@/handlers/submittedSaveFields';
import type { SubmittedSaveOperation, SubmittedSavePayload } from '@/handlers/submittedSaveTypes';
import type { CourseItem, CourseReserve } from '@/store/reserve/types';
import { useReserveStore } from '@/store/useReserveStore';
import { getAuthHeaders } from '@/store/authStore';
import { API_ENDPOINTS, DEFAULT_CONFIG } from '@/config/endpoints';
import { getSafeErrorFeedback, notify } from '@/services/notify';
import { handleSubmittedOperationError } from './submittedOperationErrors';
import type { BackendSubmission } from '@/store/reserve/submissionMapping';

export type SubmittedOperationSaveResult =
  | { success: true; saved: boolean }
  | { success: false; message: string };

function changedItemValidation(item: CourseItem, operation: Extract<SubmittedSaveOperation, { op: 'change_item' }>): string[] {
  const changes = operation.changes;
  const candidate: Partial<CourseItem> = {
    title: 'title' in changes ? item.title : 'Valid title',
    materialType: 'material_type' in changes ? item.materialType : 'book',
    ...('isbn' in changes ? { isbn: item.isbn } : {}),
    ...('doi' in changes ? { doi: item.doi } : {}),
    ...('url' in changes ? { url: item.url } : {}),
    ...('displayStartDate' in changes ? { displayStartDate: item.displayStartDate } : {}),
    ...('displayEndDate' in changes ? { displayEndDate: item.displayEndDate } : {}),
  };
  return validateReserveItem(candidate).errors;
}

function validateSubmittedPayload(
  payload: SubmittedSavePayload,
  current: ReturnType<typeof getSubmittedSaveStates>['current'],
): string | undefined {
  const items = new Map(current.items.map((item) => [item.id, item]));
  for (const operation of payload.operations) {
    if (operation.op === 'create_item') {
      const errors = validateReserveItem(items.get(operation.client_key) ?? {}).errors;
      if (errors.length) return `Item: ${errors[0]}`;
    } else if (operation.op === 'change_item') {
      const item = current.items.find((candidate) => (
        candidate.backendKind === operation.kind && candidate.backendItemId === String(operation.id)
      ));
      if (!item) return 'An edited item is no longer available in this submission.';
      const errors = changedItemValidation(item, operation);
      if (errors.length) return `Item "${item.title}": ${errors[0]}`;
    } else if ((operation.op === 'create_folder' || operation.op === 'rename_folder') && !operation.name.trim()) {
      return 'Folder name is required.';
    }
  }

  if (payload.submission?.course_title !== undefined) {
    const errors = validateCourseInfo({ courseCode: 'AA1', courseTitle: payload.submission.course_title }).errors;
    const titleError = errors.find((error) => error.startsWith('Course title'));
    if (titleError) return titleError;
  }
  if (payload.submission && Object.prototype.hasOwnProperty.call(payload.submission, 'needed_by_date') && payload.submission.needed_by_date) {
    try {
      toSubmittedCalendarDate(payload.submission.needed_by_date);
    } catch {
      return 'Needed-by date must be a valid date.';
    }
  }
  return undefined;
}

function isSavedSubmission(value: unknown): value is BackendSubmission {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return false;
  const submission = value as Record<string, unknown>;
  return typeof submission.submission_uuid === 'string'
    && typeof submission.course_code === 'string'
    && typeof submission.course_title === 'string'
    && typeof submission.faculty_display_name === 'string'
    && typeof submission.term_code === 'string'
    && typeof submission.status === 'string'
    && typeof submission.updated_at === 'string'
    && typeof submission.can_edit === 'boolean'
    && Array.isArray(submission.folders)
    && Array.isArray(submission.unfoldered_items);
}

async function reportUncertainSuccess(reserve: CourseReserve, body?: unknown): Promise<SubmittedOperationSaveResult> {
  try {
    await useReserveStore.getState().fetchSubmissionDetails(reserve.id, true);
  } catch {
    // The persistent toast below still explains that the request may have completed.
  }
  const feedback = getSafeErrorFeedback(body, 'The save may have gone through. Your local work is still here; refresh to check.');
  notify.error(feedback.message, { reference: feedback.reference });
  return { success: false, message: feedback.message };
}

export async function saveSubmittedOperations(reserve: CourseReserve): Promise<SubmittedOperationSaveResult> {
  try {
    const states = getSubmittedSaveStates(reserve);
    const payload = buildSubmittedSave(states.baseline, states.current);
    const validationError = validateSubmittedPayload(payload, states.current);
    if (validationError) {
      notify.error(validationError);
      return { success: false, message: validationError };
    }
    if (payload.operations.length === 0 && !payload.submission) {
      notify.info('There is nothing to save.');
      return { success: true, saved: false };
    }

    const url = `${API_ENDPOINTS.COURSE_RESERVES.BASE_URL}${API_ENDPOINTS.COURSE_RESERVES.FACULTY_SUBMISSION_UPDATE.replace(':uuid', reserve.id)}`;
    const response = await fetch(url, {
      method: 'PUT',
      ...DEFAULT_CONFIG,
      headers: {
        ...(DEFAULT_CONFIG.headers || {}),
        'Content-Type': 'application/json',
        ...getAuthHeaders(),
      },
      body: JSON.stringify(payload),
    });
    if (!response.ok) {
      await handleSubmittedOperationError(response, reserve);
      return { success: false, message: 'Submitted changes were not saved.' };
    }

    let body: unknown;
    try {
      body = await response.json();
    } catch {
      return reportUncertainSuccess(reserve);
    }
    if (!isSavedSubmission(body)) return reportUncertainSuccess(reserve, body);

    try {
      useReserveStore.getState().adoptSavedSubmission(reserve.id, body);
    } catch {
      return reportUncertainSuccess(reserve, body);
    }
    notify.success('Submitted changes saved');
    return { success: true, saved: true };
  } catch (error) {
    const feedback = getSafeErrorFeedback(error, "Couldn't save submitted changes. Your local work is still here.");
    notify.error(feedback.message, { reference: feedback.reference });
    return { success: false, message: feedback.message };
  }
}
