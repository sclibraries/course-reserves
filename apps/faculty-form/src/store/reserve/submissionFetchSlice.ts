import type { CourseReserve, ReserveSlice, SubmissionRefetchOptions } from './types';
import { mergeRefetchedSubmission } from './submissionRefetchMerge';
import { adoptSubmittedServerReserve, refreshSubmittedReserve } from './submittedEditSession';
import { readAllSubmissions } from '@/services/api/facultySubmissionsApi';
import { mapSubmissionDetailItem, mapSubmissionIndexItem } from './submissionMapping';
import type { BackendSubmission } from './submissionMapping';

const submissionSaveSequences = new Map<string, number>();

const getSubmissionSaveSequence = (submissionId: string) => submissionSaveSequences.get(submissionId) ?? 0;

const readStartedBeforeSave = (submissionId: string, sequencesAtStart: Map<string, number>) => (
  sequencesAtStart.has(submissionId)
  && sequencesAtStart.get(submissionId) !== getSubmissionSaveSequence(submissionId)
);

const readPage = async (url: string) => {
  const { getAuthHeaders } = await import('../authStore');
  const response = await fetch(url, {
    method: 'GET',
    headers: { Accept: 'application/json', ...getAuthHeaders() },
  });
  if (!response.ok) throw new Error(`HTTP ${response.status}: ${response.statusText}`);
  return response.json();
};

export const createSubmissionFetchSlice: ReserveSlice<
  'fetchSubmissions' | 'fetchSubmissionDetails' | 'adoptSavedSubmission'
> = (set, get) => ({
  adoptSavedSubmission: (reserveId, response) => {
    const current = get().reserves.find((reserve) => reserve.id === reserveId);
    if (!current) return;
    submissionSaveSequences.set(reserveId, getSubmissionSaveSequence(reserveId) + 1);

    const adopted = adoptSubmittedServerReserve({
      ...mapSubmissionDetailItem(response),
      access: current.access,
      proxyCanEdit: current.proxyCanEdit,
      assigneeStaffUserId: current.assigneeStaffUserId,
    });
    set((state) => ({
      reserves: state.reserves.map((reserve) => reserve.id === reserveId ? adopted : reserve),
    }));
  },

  fetchSubmissions: async (silent = false) => {
    const sequencesAtStart = new Map(get().reserves.map((reserve) => [
      reserve.id,
      getSubmissionSaveSequence(reserve.id),
    ]));
    if (!silent) set({ loading: true, error: null });

    try {
      const submissions = await readAllSubmissions(readPage);
      console.log('📦 Fetched submissions from backend:', submissions);
      const backendReserves: CourseReserve[] = submissions
        .map((item) => mapSubmissionIndexItem(item));

      set((state) => {
        const serverIds = new Set(backendReserves.map((reserve) => reserve.id));
        const localById = new Map((state.reserves || []).map((reserve) => [reserve.id, reserve]));
        const localDrafts = (state.reserves || []).filter((reserve) => (
          reserve.id.startsWith('reserve-') &&
          (!reserve.submissionUuid || !serverIds.has(reserve.submissionUuid))
        ));
        const refreshedServerReserves = backendReserves
          .map((serverReserve) => {
            if (readStartedBeforeSave(serverReserve.id, sequencesAtStart)) {
              return localById.get(serverReserve.id);
            }
            return serverReserve.status === 'draft'
              ? serverReserve
              : refreshSubmittedReserve(localById.get(serverReserve.id), serverReserve).reserve;
          })
          .filter((reserve): reserve is CourseReserve => reserve !== undefined);
        const omittedAcknowledgedReserves = (state.reserves || []).filter((reserve) => (
          readStartedBeforeSave(reserve.id, sequencesAtStart) && !serverIds.has(reserve.id)
        ));
        const merged = [...localDrafts, ...refreshedServerReserves, ...omittedAcknowledgedReserves];
        const hasChanged = JSON.stringify(state.reserves) !== JSON.stringify(merged);
        if (!hasChanged && silent) return state;
        return { reserves: merged, loading: false, error: null };
      });

      if (!silent) console.log('✅ Updated reserves from backend:', { count: backendReserves.length });
    } catch (error) {
      console.error('❌ Failed to fetch submissions:', error);
      const errorMessage = error instanceof Error ? error.message : 'Unknown error';
      if (!silent) set({ loading: false, error: errorMessage });
    }
  },

  fetchSubmissionDetails: async (
    submissionId: string,
    silent = false,
    refetchOptions?: SubmissionRefetchOptions
  ) => {
    try {
      if (submissionId.startsWith('reserve-')) {
        return get().reserves.find((item) => item.id === submissionId) || null;
      }
      const saveSequenceAtStart = getSubmissionSaveSequence(submissionId);

      const submissions = await readAllSubmissions(readPage);
      const submission = submissions.find((item) => (
        item.submission_uuid === submissionId
      ));
      if (!submission) {
        console.error('Submission not found:', submissionId);
        return null;
      }
      if (saveSequenceAtStart !== getSubmissionSaveSequence(submissionId)) {
        return get().reserves.find((item) => item.id === submissionId) ?? null;
      }

      console.log('📦 Fetched submission details:', submission);
      const serverReserve = mapSubmissionDetailItem(submission);
      let mergedReserve = serverReserve;
      let hasRemoteItemsChanged = false;
      set((state) => {
        const existingIndex = state.reserves.findIndex((item) => item.id === submissionId);
        const existingReserve = existingIndex >= 0 ? state.reserves[existingIndex] : undefined;
        if (serverReserve.status === 'draft') {
          const result = mergeRefetchedSubmission(
            existingReserve,
            serverReserve,
            refetchOptions?.previousServerReserve
          );
          mergedReserve = result.reserve;
          hasRemoteItemsChanged = result.hasRemoteItemsChanged;
        } else {
          const result = refreshSubmittedReserve(existingReserve, serverReserve);
          mergedReserve = result.reserve;
          hasRemoteItemsChanged = result.hasRemoteDataChanged === true;
        }
        if (existingReserve && JSON.stringify(existingReserve) === JSON.stringify(mergedReserve) && silent) {
          return state;
        }
        if (existingIndex >= 0) {
          return { reserves: state.reserves.map((item) => item.id === submissionId ? mergedReserve : item) };
        }
        return { reserves: [...state.reserves, mergedReserve] };
      });
      refetchOptions?.onServerReserveFetched?.(serverReserve);
      refetchOptions?.onRemoteItemsChanged?.(hasRemoteItemsChanged);
      return mergedReserve;
    } catch (error) {
      console.error('❌ Failed to fetch submission details:', error);
      return null;
    }
  },
});
