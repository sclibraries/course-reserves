import { useCallback, useEffect, useRef, useState } from 'react';
import type { CourseReserve } from '@/store/courseReservesStore';
import { useDraftStore } from '@/store/draftStore';
import { useReserveStore } from '@/store/useReserveStore';
import { buildSubmissionPayload } from '@/handlers/submissionPayload';
import { getSafeErrorFeedback, notify } from '@/services/notify';
import { SUBMITTED_SAVE_CONTENTION_MESSAGE } from '@/services/submittedOperationErrors';
import {
  getDraft,
  getFolderNameTakenMessage,
  isDraftConflict,
  isSaveContention,
  isRetryableSaveError,
  syncDraft,
  submitDraft as submitServerDraft,
  draftServerUuid,
} from '@/services/api/facultyDraftApi';

export type DraftSaveStatus = 'idle' | 'saving' | 'saved' | 'retrying' | 'conflict' | 'error';
const MAX_SAVE_CONTENTION_RETRIES = 3;

interface ServerDraftSyncConfig {
  autoSaveDelay?: number;
  autoSaveEnabled?: boolean;
}

export function useServerDraftSync(
  reserveId: string | undefined,
  reserve: CourseReserve | null | undefined,
  { autoSaveDelay = 3000, autoSaveEnabled = true }: ServerDraftSyncConfig = {},
) {
  const draftStore = useDraftStore();
  const reserveRef = useRef(reserve);
  reserveRef.current = reserve;
  const timerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const performSaveRef = useRef<() => Promise<boolean>>(async () => false);
  const inFlightPromiseRef = useRef<Promise<boolean> | null>(null);
  const conflictRef = useRef(false);
  const revisionRef = useRef(0);
  const savedRevisionRef = useRef(0);
  const retryCountRef = useRef(0);
  const contentionRetryCountRef = useRef(0);
  const [saveStatus, setSaveStatus] = useState<DraftSaveStatus>(
    reserve?.status === 'draft' && reserve.draftVersion ? 'saved' : 'idle',
  );
  const [lastSaveTime, setLastSaveTime] = useState<Date | null>(
    reserve?.status === 'draft' && reserve.draftVersion ? new Date(reserve.lastUpdated) : null,
  );
  const hasUnsavedChanges = reserveId ? draftStore.hasChanges(reserveId) : false;

  const clearTimer = useCallback(() => {
    if (timerRef.current) clearTimeout(timerRef.current);
    timerRef.current = null;
  }, []);

  const queueSave = useCallback((delay: number) => {
    clearTimer();
    timerRef.current = setTimeout(() => {
      timerRef.current = null;
      void performSaveRef.current();
    }, delay);
  }, [clearTimer]);

  const markSaved = useCallback(() => {
    draftStore.markAsSaved(reserveId!);
    setSaveStatus('saved');
  }, [draftStore, reserveId]);

  const performSave = useCallback((): Promise<boolean> => {
    if (inFlightPromiseRef.current) return inFlightPromiseRef.current;
    const current = reserveRef.current;
    if (!reserveId || !current || current.status !== 'draft' || !autoSaveEnabled || conflictRef.current) return Promise.resolve(false);
    const markConflict = () => {
      conflictRef.current = true;
      setSaveStatus('conflict');
      draftStore.setSavingStatus(reserveId, 'error');
    };

    const savedRevision = revisionRef.current;
    draftStore.setSavingStatus(reserveId, 'saving');
    draftStore.clearSaveError(reserveId);
    setSaveStatus('saving');

    const request = (async () => {
      try {
        const response = await syncDraft(current, buildSubmissionPayload(current, false));
        contentionRetryCountRef.current = 0;
        if (response.existing) {
          updateDraftIdentity(reserveId, response.submission_uuid, response.draft_version);
          markConflict();
          return false;
        }

        updateDraftIdentity(reserveId, response.submission_uuid, response.draft_version);
        retryCountRef.current = 0;
        draftStore.setSavingStatus(reserveId, 'saved');
        const savedAt = new Date();
        draftStore.setLastSaveTime(reserveId, savedAt);
        setLastSaveTime(savedAt);

        if (revisionRef.current === savedRevision) {
          savedRevisionRef.current = savedRevision;
          markSaved();
        } else {
          setSaveStatus('saving');
        }
        return true;
      } catch (error) {
        console.error('Failed to save faculty draft:', error);
        if (isDraftConflict(error)) {
          contentionRetryCountRef.current = 0;
          markConflict();
          return false;
        }
        const errorData = (error as { response?: { data?: unknown } })?.response?.data;
        const saveContention = isSaveContention(error);
        if (saveContention) {
          if (contentionRetryCountRef.current >= MAX_SAVE_CONTENTION_RETRIES) {
            clearTimer();
            setSaveStatus('error');
            draftStore.setSavingStatus(reserveId, 'error');
            const feedback = getSafeErrorFeedback(error, SUBMITTED_SAVE_CONTENTION_MESSAGE);
            draftStore.setSaveError(reserveId, feedback.message);
            notify.error(feedback.message, { reference: feedback.reference });
            return false;
          }

          contentionRetryCountRef.current += 1;
        } else {
          contentionRetryCountRef.current = 0;
        }
        const folderNameMessage = getFolderNameTakenMessage(errorData);
        if (folderNameMessage) {
          setSaveStatus('error');
          draftStore.setSavingStatus(reserveId, 'error');
          draftStore.setSaveError(reserveId, folderNameMessage);
          return false;
        }

        if (!saveContention && !isRetryableSaveError(error)) {
          setSaveStatus('error');
          draftStore.setSavingStatus(reserveId, 'error');
          draftStore.setSaveError(reserveId, 'Not saved. Please contact the library if this continues.');
          return false;
        }

        retryCountRef.current += 1;
        setSaveStatus('retrying');
        draftStore.setSavingStatus(reserveId, 'error');
        draftStore.setSaveError(reserveId, 'Not saved - retrying');
        queueSave(Math.min(autoSaveDelay * (2 ** Math.min(retryCountRef.current - 1, 5)), 60000));
        return false;
      } finally {
        inFlightPromiseRef.current = null;
        if (revisionRef.current !== savedRevision && !conflictRef.current && !timerRef.current) {
          queueSave(0);
        }
      }
    })();
    inFlightPromiseRef.current = request;
    return request;
  }, [autoSaveDelay, autoSaveEnabled, clearTimer, draftStore, markSaved, queueSave, reserveId]);
  performSaveRef.current = performSave;

  const saveDraft = useCallback(async (): Promise<boolean> => {
    clearTimer();
    retryCountRef.current = 0;
    contentionRetryCountRef.current = 0;
    const current = reserveRef.current;
    if (current?.submissionUuid && savedRevisionRef.current === revisionRef.current) return true;
    if (!current?.submissionUuid && savedRevisionRef.current === revisionRef.current) return false;
    return performSave();
  }, [clearTimer, performSave]);

  const markChanged = useCallback(() => {
    if (!reserveId || !autoSaveEnabled || reserveRef.current?.status !== 'draft' || conflictRef.current) return;
    revisionRef.current += 1;
    retryCountRef.current = 0;
    contentionRetryCountRef.current = 0;
    draftStore.markAsChanged(reserveId);
    draftStore.clearSaveError(reserveId);
    setSaveStatus('idle');
    queueSave(autoSaveDelay);
  }, [autoSaveDelay, autoSaveEnabled, draftStore, queueSave, reserveId]);

  const ensureServerUuid = useCallback(async (): Promise<string | undefined> => {
    let current = useReserveStore.getState().getReserveById(reserveId || '') || reserveRef.current;
    const uuid = draftServerUuid(current);
    if (uuid) return uuid;
    if (!reserveId || !autoSaveEnabled || current?.status !== 'draft') return undefined;

    markChanged();
    if (!(await saveDraft())) return undefined;
    current = useReserveStore.getState().getReserveById(reserveId) || reserveRef.current;
    return draftServerUuid(current);
  }, [autoSaveEnabled, markChanged, reserveId, saveDraft]);

  const loadLatestVersion = useCallback(async () => {
    const current = reserveRef.current;
    const uuid = draftServerUuid(current);
    if (!reserveId || !uuid) return false;

    try {
      const latest = await getDraft(uuid);
      const replacement = { ...latest, id: reserveId, submissionUuid: uuid };
      reserveRef.current = replacement;
      useReserveStore.getState().updateReserve(reserveId, replacement);
      conflictRef.current = false;
      revisionRef.current += 1;
      savedRevisionRef.current = revisionRef.current;
      markSaved();
      draftStore.setSavingStatus(reserveId, 'saved');
      const savedAt = new Date();
      draftStore.setLastSaveTime(reserveId, savedAt);
      setLastSaveTime(savedAt);
      return true;
    } catch (error) {
      console.error('Failed to load latest faculty draft:', error);
      return false;
    }
  }, [draftStore, markSaved, reserveId]);

  const submitCurrentDraft = useCallback(async (_emailConfirmation: boolean): Promise<string | null> => {
    let current = reserveRef.current;
    if (!current || conflictRef.current) return null;
    const needsSave = !current.submissionUuid || savedRevisionRef.current !== revisionRef.current;
    if (needsSave && (current.items.length > 0 || current.folders.length > 0) && !current.submissionUuid) {
      if (!(await performSave())) return null;
    } else if (needsSave && !(await saveDraft())) {
      return null;
    }

    current = useReserveStore.getState().getReserveById(reserveId || '') || reserveRef.current;
    const uuid = draftServerUuid(current);
    if (!uuid) return null;
    await submitServerDraft(uuid);
    return uuid;
  }, [performSave, reserveId, saveDraft]);

  useEffect(() => { if (!autoSaveEnabled) clearTimer(); }, [autoSaveEnabled, clearTimer]);

  useEffect(() => {
    if (hasUnsavedChanges || reserve?.status !== 'draft' || !reserve.draftVersion || conflictRef.current) return;
    setSaveStatus((current) => current === 'idle' ? 'saved' : current);
    setLastSaveTime((current) => current || new Date(reserve.lastUpdated));
  }, [hasUnsavedChanges, reserve?.draftVersion, reserve?.lastUpdated, reserve?.status]);

  useEffect(() => {
    const handlePageHide = () => {
      if (draftStore.hasChanges(reserveId || '') && !conflictRef.current) {
        clearTimer();
        void performSaveRef.current();
      }
    };
    window.addEventListener('pagehide', handlePageHide);
    return () => window.removeEventListener('pagehide', handlePageHide);
  }, [clearTimer, draftStore, reserveId]);

  useEffect(() => () => clearTimer(), [clearTimer]);

  return {
    saveDraft,
    ensureServerUuid,
    markChanged,
    saveStatus,
    lastSaveTime,
    saveError: draftStore.getSaveError(reserveId || '') || (saveStatus === 'retrying' ? 'Not saved - retrying' : null),
    hasUnsavedChanges,
    isSaving: saveStatus === 'saving',
    hasConflict: saveStatus === 'conflict',
    loadLatestVersion,
    submitCurrentDraft,
  };
}


function updateDraftIdentity(reserveId: string, submissionUuid: string, draftVersion: number) {
  const current = useReserveStore.getState().getReserveById(reserveId);
  if (!current) return;
  useReserveStore.getState().updateReserve(reserveId, { submissionUuid, draftVersion });
}
