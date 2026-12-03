import { useCallback, useEffect, useRef, useState } from 'react';
import { useReserveStore } from '@/store/useReserveStore';
import { getSubmittedEditStatus, hasUnsavedSubmittedEdits } from '@/store/reserve/submittedEditSession';
import type { CourseReserve } from '@/store/courseReservesStore';

type LoadPhase = 'loading' | 'failed' | 'loaded';
type LoadState = { id: string; phase: LoadPhase } | undefined;

export function useSubmittedEditSession(id: string | undefined, reserve: CourseReserve | undefined) {
  const isServerSubmission = !!reserve && reserve.status !== 'draft';
  const editStatus = isServerSubmission ? getSubmittedEditStatus(reserve) : null;
  const needsServerCopy = editStatus?.kind === 'untracked';
  const [loadState, setLoadState] = useState<LoadState>();
  const requestedIdRef = useRef<string>();

  const loadServerCopy = useCallback(async () => {
    if (!id) return;
    requestedIdRef.current = id;
    setLoadState({ id, phase: 'loading' });
    const serverReserve = await useReserveStore.getState().fetchSubmissionDetails(id, true);
    setLoadState({ id, phase: serverReserve ? 'loaded' : 'failed' });
  }, [id]);

  useEffect(() => {
    if (!needsServerCopy) {
      requestedIdRef.current = undefined;
      return;
    }
    if (id && requestedIdRef.current !== id) void loadServerCopy();
  }, [id, loadServerCopy, needsServerCopy]);

  const phase = loadState?.id === id ? loadState.phase : undefined;
  const retry = useCallback(() => {
    requestedIdRef.current = undefined;
    void loadServerCopy();
  }, [loadServerCopy]);

  return {
    isServerSubmission,
    isDirty: !!reserve && !!editStatus && hasUnsavedSubmittedEdits(reserve, editStatus),
    isReadOnly: needsServerCopy,
    hasOldCopyNotice: editStatus?.kind === 'tracked' && phase === 'loaded',
    loadError: needsServerCopy && phase === 'failed',
    retry,
  };
}
