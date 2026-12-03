import { getSafeErrorFeedback, notify } from '@/services/notify';
import { useReserveStore } from '@/store/useReserveStore';

export const handleSubmissionLocked = async (response: Response, reserve: { id: string }): Promise<string> => {
  let lockData: { locked_by?: string | null; locked_at?: string | null; lock_reason?: string | null } = {};
  try {
    lockData = await response.json();
  } catch {
    // Preserve the previous fallback for a non-JSON lock response.
  }
  useReserveStore.getState().applyLockState(reserve.id, lockData);
  const feedback = getSafeErrorFeedback(lockData, 'This submission can no longer be edited');
  notify.error(feedback.message, { reference: feedback.reference });
  return feedback.message;
};

export const handleSubmitFailure = async (
  response: Response,
  reserve: { id: string },
  getErrorMessage: (response: Response) => Promise<string | Error>
): Promise<string | void> => {
  if (response.status === 423) {
    return handleSubmissionLocked(response, reserve);
  }

  const error = await getErrorMessage(response);
  throw error instanceof Error ? error : new Error(error);
};
