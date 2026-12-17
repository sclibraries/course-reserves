import { getSafeErrorFeedback, notify } from '@/services/notify';
import { handleSubmissionLocked } from '@/services/submissionUpdateErrors';
import type { CourseReserve } from '@/store/reserve/types';
import { recoverSubmittedConflict } from '@/store/reserve/submittedConflictRecovery';
import type { SubmittedSaveConflict } from '@/handlers/submittedSaveTypes';
import { useReserveStore } from '@/store/useReserveStore';
import { AMBIGUOUS_FOLDER_ERROR } from '@/utils/submittedLayoutChecks';

type SubmittedOperationErrorAction = 'recover' | 'keep' | 'folder-name' | 'refresh' | 'refresh-access' | 'generic';
type SubmittedOperationErrorRule = { action: 'locked' } | { action: SubmittedOperationErrorAction; message: string };

const GENERIC_ERROR: SubmittedOperationErrorRule = {
  action: 'generic',
  message: "Couldn't save submitted changes. Your local work is still here.",
};
const RECOVERY_FAILURE_MESSAGE = "Couldn't restore changes after the submission changed. Your local work is still here.";
export const SUBMITTED_SAVE_CONTENTION_MESSAGE = 'Items kept changing. Your changes are still here; try saving again.';

const ERROR_RULES: Record<string, SubmittedOperationErrorRule> = {
  '409:item_locked': { action: 'recover', message: 'Some item changes conflict with updates made by library staff.' },
  '409:order_stale': { action: 'recover', message: 'The submission order changed while you were editing.' },
  '409:save_contention': { action: 'keep', message: SUBMITTED_SAVE_CONTENTION_MESSAGE },
  '409:folder_ambiguous': { action: 'folder-name', message: AMBIGUOUS_FOLDER_ERROR },
  '409:folder_name_shared': { action: 'folder-name', message: "This folder can't be renamed or deleted because its name is shared. To change it, send a message." },
  '422:folder_name_taken': { action: 'folder-name', message: 'A folder already uses that name. Choose another folder name.' },
  '422:unknown_folder': { action: 'refresh', message: 'A folder is no longer available. Reload the submission and review your changes.' },
  '422:item_read_only': { action: 'refresh', message: 'An item can no longer be edited. Reload the submission and review your changes.' },
  '422:duplicate_reference': { action: 'refresh', message: 'The save contained a repeated item or folder. Reload the submission and review your changes.' },
  '422:payload_format': { action: 'refresh', message: 'The save format was rejected. Reload the submission and review your changes.' },
  '404:item_not_found': { action: 'keep', message: 'An item was not found. Your changes are still here; no new item was created.' },
  '423:*': { action: 'locked' },
  '400:*': { action: 'refresh-access', message: 'This submission may no longer be editable. Your changes are still here; refresh its access and status.' },
  '*:*': GENERIC_ERROR,
};

export function getSubmittedOperationErrorRule(status: number, errorCode?: string): SubmittedOperationErrorRule {
  return ERROR_RULES[`${status}:${errorCode ?? '*'}`] ?? ERROR_RULES[`${status}:*`] ?? GENERIC_ERROR;
}

const isRecord = (value: unknown): value is Record<string, unknown> => (
  typeof value === 'object' && value !== null && !Array.isArray(value)
);

async function readBody(response: Response): Promise<unknown> {
  try {
    return await response.clone().json();
  } catch {
    return undefined;
  }
}

function isConflict(value: unknown): value is SubmittedSaveConflict {
  if (!isRecord(value)) return false;
  if (value.error_code === 'order_stale') return true;
  return value.error_code === 'item_locked'
    && Array.isArray(value.conflicts)
    && Array.isArray(value.folder_conflicts);
}

function conflictMessage(
  message: string,
  restored: { kind: 'item' | 'folder'; title: string; removed: boolean }[],
  reorder: string[],
): string {
  const restoredText = restored.length
    ? `Restored: ${restored.map(({ kind, title, removed }) => `${kind} "${title}"${removed ? ' (no longer available)' : ''}`).join(', ')}.`
    : 'Your changes were compared with the latest submission.';
  const reorderText = reorder.length
    ? ` Please reorder items in ${reorder.map((container) => container === 'root' ? 'the root list' : `"${container}"`).join(' and ')}.`
    : '';
  return `${message} ${restoredText}${reorderText}`;
}

async function recoverConflict(
  body: unknown,
  reserve: CourseReserve,
  message: string,
): Promise<string> {
  if (!isConflict(body)) return RECOVERY_FAILURE_MESSAGE;

  let serverReserve: CourseReserve | undefined;
  try {
    await useReserveStore.getState().fetchSubmissionDetails(reserve.id, true, {
      onServerReserveFetched: (server) => { serverReserve = server; },
    });
  } catch {
    // The visible error below reports that local work could not be reconciled.
  }

  if (!serverReserve) return RECOVERY_FAILURE_MESSAGE;

  try {
    const result = recoverSubmittedConflict(reserve, serverReserve, body);
    if (result.kind === 'unresolved') return RECOVERY_FAILURE_MESSAGE;
    useReserveStore.getState().updateReserve(reserve.id, result.reserve);
    return conflictMessage(message, result.restored, result.reorder);
  } catch {
    return RECOVERY_FAILURE_MESSAGE;
  }
}

export async function handleSubmittedOperationError(response: Response, reserve: CourseReserve): Promise<string> {
  const body = await readBody(response);
  const errorCode = isRecord(body) && typeof body.error_code === 'string' ? body.error_code : undefined;
  const rule = getSubmittedOperationErrorRule(response.status, errorCode);
  if (rule.action === 'locked') {
    return handleSubmissionLocked(response, reserve);
  }

  const feedback = getSafeErrorFeedback(body, rule.message);
  let message = feedback.message;
  if (rule.action === 'recover') {
    message = await recoverConflict(body, reserve, feedback.message);
  } else if (rule.action === 'refresh-access') {
    try {
      await useReserveStore.getState().fetchSubmissionDetails(reserve.id, true);
    } catch {
      // The mapped error below still reports the server reference and keeps local work.
    }
  }
  notify.error(message, { reference: feedback.reference });
  return message;
}
