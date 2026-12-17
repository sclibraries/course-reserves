import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CourseItem, CourseReserve } from '@/store/reserve/types';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import { SUBMITTED_SAVE_CONTENTION_MESSAGE } from '@/services/submittedOperationErrors';

vi.mock('@/services/submittedOperationSave', () => ({ saveSubmittedOperations: vi.fn() }));

vi.mock('@/services/notify', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/notify')>();
  return { ...actual, notify: { success: vi.fn(), error: vi.fn(), info: vi.fn() } };
});

vi.mock('@/config/endpoints', () => ({
  API_ENDPOINTS: {
    COURSE_RESERVES: {
      BASE_URL: 'https://api.test',
      FACULTY_SUBMISSION_SUBMIT_COMPLETE: '/faculty-submission/submit-complete',
      FACULTY_SUBMISSION_UPDATE: '/faculty-submission/:uuid',
    },
  },
  DEFAULT_CONFIG: {},
}));

describe('createSubmissionHandlers', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.resetModules();
    vi.stubGlobal('localStorage', makeLocalStorageMock());
    vi.stubGlobal('fetch', vi.fn());
  });

  it('clears the local draft after a successful new submission', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { useDraftStore } = await import('@/store/draftStore');
    const reserve = buildReserve();
    const navigate = vi.fn();

    useDraftStore.getState().setDraft(reserve.id, {
      uuid: reserve.id,
      courseCode: reserve.courseCode,
      courseTitle: reserve.courseTitle,
      section: reserve.section,
      instructors: reserve.instructors,
      term: reserve.term,
      items: [],
      folders: [],
      isDraft: true,
      lastSavedAt: '2026-06-17T12:00:00.000Z',
      draftVersion: 1,
    });

    vi.mocked(fetch).mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => ({
        success: true,
        submission: {
          submission_uuid: 'submitted-uuid',
        },
      }),
    } as Response);

    const handlers = createSubmissionHandlers(
      navigate,
      reserve,
      {
        folders: [],
        ungroupedItems: reserve.items,
        mixedContent: reserve.items.map((item, position) => ({
          type: 'item' as const,
          item,
          position,
        })),
      },
      vi.fn()
    );

    handlers.confirmSubmit(false);

    await vi.waitFor(() => {
      expect(navigate).toHaveBeenCalledWith('/submission/submitted-uuid?refresh=true');
    });

    expect(useDraftStore.getState().getDraft(reserve.id)).toBeUndefined();
  });

  it('keeps the editor open and shows backend validation messages when submission fails', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { notify } = await import('@/services/notify');
    const reserve = buildReserve();
    const navigate = vi.fn();

    vi.mocked(fetch).mockResolvedValue({
      ok: false,
      status: 400,
      statusText: 'Bad Request',
      text: async () => JSON.stringify({
        message: 'Resource 0 is missing required title', reference: '7F3K2Q',
      }),
    } as Response);

    const handlers = createSubmissionHandlers(
      navigate,
      reserve,
      {
        folders: [],
        ungroupedItems: reserve.items,
        mixedContent: reserve.items.map((item, position) => ({
          type: 'item' as const,
          item,
          position,
        })),
      },
      vi.fn()
    );

    await expect(handlers.confirmSubmit(false)).resolves.toEqual({
      success: false,
      message: "Couldn't submit this reserve request",
    });
    expect(notify.error).toHaveBeenCalledWith(
      "Couldn't submit this reserve request",
      { reference: '7F3K2Q' }
    );

    expect(navigate).not.toHaveBeenCalled();
  });

  it.each([
    [422, 'roster_course_required', { error_code: 'roster_course_required' }, "This course isn't on your teaching roster for that term - contact the library", undefined],
    [403, 'roster_course_not_found', { error_code: 'roster_course_not_found' }, "This course isn't on your teaching roster for that term - contact the library", undefined],
    [422, 'folder_name_taken', { error_code: 'folder_name_taken', folder_name: 'Week 1' }, 'Two folders are named "Week 1". Rename one to save.', undefined],
    [409, 'save_contention', { error_code: 'save_contention', reference: 'CNT-409' }, SUBMITTED_SAVE_CONTENTION_MESSAGE, 'CNT-409'],
  ])('shows guidance for %s %s responses', async (status, errorCode, body, expectedMessage, expectedReference) => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { notify } = await import('@/services/notify');
    const reserve = buildReserve();

    vi.mocked(fetch).mockResolvedValue(new Response(JSON.stringify(body), {
      status,
      headers: { 'Content-Type': 'application/json' },
    }));

    const handlers = createSubmissionHandlers(vi.fn(), reserve, {
      folders: [],
      ungroupedItems: reserve.items,
      mixedContent: reserve.items.map((item, position) => ({ type: 'item' as const, item, position })),
    }, vi.fn());

    handlers.confirmSubmit(false);

    await vi.waitFor(() => {
      expect(notify.error).toHaveBeenCalledWith(
        expectedMessage,
        { reference: expectedReference }
      );
    });
  });

  it('keeps an unrelated 409 on the safe error path with one toast and no navigation', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { notify } = await import('@/services/notify');
    const { reserve, organizedContent } = buildPayloadContractScenario('draft');
    const navigate = vi.fn();

    vi.mocked(fetch).mockResolvedValue(new Response(JSON.stringify({
      error_code: 'submission_conflict',
      message: 'This submission changed elsewhere.',
      reference: '409-REF',
    }), { status: 409, headers: { 'Content-Type': 'application/json' } }));

    const handlers = createSubmissionHandlers(navigate, reserve, organizedContent, vi.fn());
    handlers.confirmSubmit(false);

    await vi.waitFor(() => {
      expect(notify.error).toHaveBeenCalledWith("Couldn't submit this reserve request", { reference: '409-REF' });
    });
    expect(notify.error).toHaveBeenCalledTimes(1);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('blocks invalid reserve data before sending a submission request', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { notify } = await import('@/services/notify');
    const reserve = {
      ...buildReserve(),
      items: [
        {
          id: 'item-1',
          title: '',
          materialType: 'book' as const,
          status: 'draft' as const,
        },
      ],
    };
    const navigate = vi.fn();

    const handlers = createSubmissionHandlers(
      navigate,
      reserve,
      {
        folders: [],
        ungroupedItems: reserve.items,
        mixedContent: reserve.items.map((item, position) => ({
          type: 'item' as const,
          item,
          position,
        })),
      },
      vi.fn()
    );

    handlers.confirmSubmit(false);

    await vi.waitFor(() => {
      expect(notify.error).toHaveBeenCalledWith('Submission failed: Item 1: Item title is required.');
    });

    expect(fetch).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('builds the create payload contract for reuse and manual items', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { useAuthStore } = await import('@/store/authStore');
    const navigate = vi.fn();
    const { reserve, organizedContent } = buildPayloadContractScenario('draft');

    useAuthStore.setState({
      user: {
        iat: 1,
        exp: 2,
        id: 'faculty-1',
        username: 'faculty1',
        full_name: 'Faculty One',
        email: 'faculty1@example.test',
        role: 'faculty',
        institution: 'SM',
      },
      isAuthenticated: true,
    });

    vi.mocked(fetch).mockResolvedValue(successfulSubmissionResponse('created-uuid'));

    const handlers = createSubmissionHandlers(navigate, reserve, organizedContent, vi.fn());

    handlers.confirmSubmit(true);

    await vi.waitFor(() => {
      expect(fetch).toHaveBeenCalledTimes(1);
    });

    await vi.waitFor(() => {
      expect(navigate).toHaveBeenCalledWith('/submission/created-uuid?refresh=true');
    });

    const [url, request] = vi.mocked(fetch).mock.calls[0];
    const payload = JSON.parse(String((request as RequestInit).body));

    expect(url).toBe('https://api.test/faculty-submission/submit-complete');
    expect((request as RequestInit).method).toBe('POST');
    expect(payload.courseInfo).toMatchObject({
      courseCode: 'BIO 220',
      courseTitle: 'Ecology',
      term: '2026FA',
    });
    expect(payload).toMatchObject({
      its_course_id: 'BIO-220-01-202701',
      academic_period: 'AP_202701',
    });
    expect(payload.displayOrder).toEqual([
      { type: 'folder', id: 'folder-week-1', displayPosition: 0 },
      { type: 'item', id: 'manual-article', displayPosition: 1 },
    ]);
    expect(payload.folders).toEqual([
      expect.objectContaining({
        id: 'folder-week-1',
        backendFolderId: 'backend-folder-1',
        title: 'Week 1',
        position: 0,
      }),
    ]);
    expect(payload.resources).toHaveLength(2);
    expect(payload.resources[0]).toMatchObject({
      is_reuse: true,
      source_barcode: 'BC123',
      source_call_number: 'QC 903 .C55',
      source_resource_id: 'holdings-1',
      source_folio_instance_id: 'instance-1',
      display_order: 0,
      folder_name: 'Week 1',
      position_in_folder: 0,
      faculty_notes: 'Use chapter 1',
      resource_data: {
        id: 'reuse-book',
        title: 'Climate Book',
        authors: 'Reuse Author',
        materialType: 'book',
        isbn: '9780000000000',
        displayStartDate: '2026-09-01',
        displayEndDate: '2026-12-15',
        barcode: 'BC123',
        callNumber: 'QC 903 .C55',
        instanceId: 'instance-1',
        holdingsId: 'holdings-1',
        copiedItem: {
          barcode: 'BC123',
          effectiveCallNumberComponents: {
            callNumber: 'QC 903 .C55',
          },
        },
      },
    });
    expect(payload.resources[1]).toMatchObject({
      is_reuse: false,
      display_order: 1,
      folder_name: null,
      position_in_folder: null,
      resource_data: {
        id: 'manual-article',
        title: 'Manual Article',
        materialType: 'article',
        doi: '10.1000/example',
        issn: '2049-3630',
        eds: {
          dbId: 'synthetic-database',
          an: 'synthetic-an',
          plink: 'https://search.ebscohost.com/record/synthetic',
        },
        url: 'https://example.test/article',
        displayStartDate: '2026-09-08',
        displayEndDate: '2026-10-01',
      },
    });
    expect(payload.items[0]).toMatchObject({
      id: 'reuse-book',
      hasAttachment: true,
      attachmentName: 'legacy-scan.pdf',
      attachmentSize: 4096,
      attachmentType: 'application/pdf',
    });
    expect(JSON.stringify(payload)).not.toMatch(/attachment file|file delivered|files delivered/i);
    expect(payload.metadata).toMatchObject({
      totalItems: 2,
      totalFolders: 1,
      itemsInFolders: 1,
      ungroupedItems: 1,
      reuseItems: 1,
      newItems: 1,
      emailConfirmation: true,
      submittedBy: {
        id: 'faculty-1',
        username: 'faculty1',
        fullName: 'Faculty One',
      },
    });
  });

  it.each(['submitted', 'in_review', 'partially_complete'])(
    'saves a tracked editable %s request as operations before whole-reserve validation',
    async (status) => {
      const { createSubmissionHandlers } = await import('./submissionHandlers');
      const { saveSubmittedOperations } = await import('@/services/submittedOperationSave');
      const { useDraftStore } = await import('@/store/draftStore');
      const { reserve, organizedContent } = trackedReserve(status, true);
      const submitDraft = vi.fn(async () => null);
      const navigate = vi.fn();

      useDraftStore.getState().markAsChanged(reserve.id);
      vi.mocked(saveSubmittedOperations).mockResolvedValue({ success: true, saved: true });

      const handlers = createSubmissionHandlers(navigate, reserve, organizedContent, vi.fn(), {
        submitDraft,
        hasUnsavedChanges: true,
      });

      await expect(handlers.confirmSubmit(false)).resolves.toEqual({ success: true });

      expect(saveSubmittedOperations).toHaveBeenCalledWith(reserve);
      expect(submitDraft).not.toHaveBeenCalled();
      expect(fetch).not.toHaveBeenCalled();
      expect(navigate).toHaveBeenCalledWith('/submission/reserve-1?refresh=true');
      expect(useDraftStore.getState().hasChanges(reserve.id)).toBe(false);
    },
  );

  it.each([
    {
      description: 'a no-op',
      result: { success: true as const, saved: false },
      expected: { success: true as const },
    },
    {
      description: 'a failed save',
      result: { success: false as const, message: 'Could not save. Reference: R7K2Q9' },
      expected: { success: false as const, message: 'Could not save. Reference: R7K2Q9' },
    },
  ])('does not clean up or navigate after $description', async ({ result, expected }) => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { saveSubmittedOperations } = await import('@/services/submittedOperationSave');
    const { notify } = await import('@/services/notify');
    const { useDraftStore } = await import('@/store/draftStore');
    const { useAddedMaterialsVisitStore } = await import('@/store/addedMaterialsVisitStore');
    const { reserve, organizedContent } = trackedReserve('submitted');
    const otherVisit = { id: 'other-item', title: 'Other request item' };
    const currentVisit = { id: 'new-item', title: 'New request item' };
    const navigate = vi.fn();
    useDraftStore.getState().setDraft(reserve.id, { uuid: reserve.id } as never);
    useDraftStore.getState().markAsChanged(reserve.id);
    useAddedMaterialsVisitStore.getState().add(reserve.id, currentVisit);
    useAddedMaterialsVisitStore.getState().add('other-reserve', otherVisit);
    vi.mocked(saveSubmittedOperations).mockImplementation(async () => {
      if (!result.success) notify.error(result.message, { reference: 'R7K2Q9' });
      return result;
    });

    const handlers = createSubmissionHandlers(navigate, reserve, organizedContent, vi.fn());

    await expect(handlers.confirmSubmit(false)).resolves.toEqual(expected);

    expect(useDraftStore.getState().getDraft(reserve.id)).toBeDefined();
    expect(useDraftStore.getState().hasChanges(reserve.id)).toBe(true);
    expect(useAddedMaterialsVisitStore.getState().itemsByReserve[reserve.id]).toEqual([currentVisit]);
    expect(useAddedMaterialsVisitStore.getState().itemsByReserve['other-reserve']).toEqual([otherVisit]);
    expect(navigate).not.toHaveBeenCalled();
    expect(fetch).not.toHaveBeenCalled();
    if (!result.success) expect(notify.error).toHaveBeenCalledTimes(1);
  });

  it.each([
    { description: 'an untracked request', kind: 'untracked' },
    { description: 'a locked request', kind: 'locked' },
    { description: 'an unlocked proxy request with no edit permission', kind: 'proxy' },
  ])('does not submit $description', async ({ kind }) => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { saveSubmittedOperations } = await import('@/services/submittedOperationSave');
    const { reserve, organizedContent } = trackedReserve('submitted');
    let blocked: CourseReserve;
    if (kind === 'untracked') {
      blocked = { ...reserve, submittedBaseline: undefined };
    } else if (kind === 'locked') {
      blocked = { ...reserve, isLocked: true, canEdit: true };
    } else {
      blocked = { ...reserve, access: 'proxy', proxyCanEdit: false, isLocked: false, canEdit: false };
    }
    const handlers = createSubmissionHandlers(vi.fn(), blocked, organizedContent, vi.fn());

    await expect(handlers.confirmSubmit(false)).resolves.toMatchObject({ success: false });

    expect(saveSubmittedOperations).not.toHaveBeenCalled();
    expect(fetch).not.toHaveBeenCalled();
  });

  it('keeps an acknowledged operations save successful when draft cleanup throws', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { saveSubmittedOperations } = await import('@/services/submittedOperationSave');
    const { notify } = await import('@/services/notify');
    const { useDraftStore } = await import('@/store/draftStore');
    const { reserve, organizedContent } = trackedReserve('submitted');
    const navigate = vi.fn();

    vi.spyOn(useDraftStore.getState(), 'deleteDraft').mockImplementation(() => {
      throw new Error('Synthetic local cleanup failure');
    });
    vi.mocked(saveSubmittedOperations).mockImplementation(async () => {
      notify.success('Submitted changes saved');
      return { success: true, saved: true };
    });

    const handlers = createSubmissionHandlers(navigate, reserve, organizedContent, vi.fn());

    await expect(handlers.confirmSubmit(false)).resolves.toEqual({ success: true });

    expect(notify.success).toHaveBeenCalledTimes(1);
    expect(notify.error).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('adds acting_for_faculty_id to a new submission only at the top level', async () => {
    const { createSubmissionHandlers } = await import('./submissionHandlers');
    const { useActingForStore } = await import('@/store/actingForStore');
    const { useAuthStore } = await import('@/store/authStore');
    const { reserve, organizedContent } = buildPayloadContractScenario('draft');
    useActingForStore.getState().selectFaculty({ username: 'test-faculty', displayName: 'Test Faculty' });
    useAuthStore.setState({
      user: {
        iat: 1,
        exp: 2,
        id: 'faculty-1',
        username: 'faculty1',
        full_name: 'Faculty One',
        email: 'faculty1@example.test',
        role: 'faculty',
        institution: 'SM',
      },
      isAuthenticated: true,
    });
    vi.mocked(fetch).mockResolvedValue(successfulSubmissionResponse('created-uuid'));

    const handlers = createSubmissionHandlers(vi.fn(), reserve, organizedContent, vi.fn());
    handlers.confirmSubmit(false);

    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    const [, request] = vi.mocked(fetch).mock.calls[0];
    const payload = JSON.parse(String((request as RequestInit).body));

    expect(payload.acting_for_faculty_id).toBe('test-faculty');
    expect(payload.its_course_id).toBe('BIO-220-01-202701');
    expect(payload.academic_period).toBe('AP_202701');
    expect(payload.metadata.submittedBy.username).toBe('faculty1');
    expect(payload.metadata).not.toHaveProperty('acting_for_faculty_id');
  });
});

function makeLocalStorageMock() {
  let store: Record<string, string> = {};

  return {
    getItem: (key: string) => (key in store ? store[key] : null),
    setItem: (key: string, value: string) => {
      store[key] = String(value);
    },
    removeItem: (key: string) => {
      delete store[key];
    },
    clear: () => {
      store = {};
    },
  };
}

function buildReserve() {
  return {
    id: 'reserve-1',
    courseCode: 'ENG 101',
    courseTitle: 'Intro to Literature',
    section: '01',
    instructors: 'Prof. Example',
    term: '2026SP',
    status: 'draft' as const,
    lastUpdated: '2026-06-17T12:00:00.000Z',
    folders: [],
    layout: [{ kind: 'item' as const, id: 'item-1' }],
    items: [
      {
        id: 'item-1',
        title: 'Example Book',
        materialType: 'book' as const,
        status: 'draft' as const,
      },
    ],
  };
}

function successfulSubmissionResponse(submissionUuid: string) {
  return {
    ok: true,
    status: 200,
    json: async () => ({
      success: true,
      submission: {
        submission_uuid: submissionUuid,
      },
    }),
  } as Response;
}

function buildPayloadContractScenario(status: 'draft' | 'submitted') {
  const reuseItem = {
    id: 'reuse-book',
    backendItemId: 'backend-reuse-1',
    title: 'Climate Book',
    authors: 'Reuse Author',
    isbn: '9780000000000',
    materialType: 'book' as const,
    status: 'needs-review' as const,
    notes: 'Use chapter 1',
    folderId: 'folder-week-1',
    displayStartDate: '2026-09-01',
    displayEndDate: '2026-12-15',
    hasAttachment: true,
    attachmentName: 'legacy-scan.pdf',
    attachmentSize: 4096,
    attachmentType: 'application/pdf',
    barcode: 'BC123',
    callNumber: 'QC 903 .C55',
    holdingsId: 'holdings-1',
    instanceId: 'instance-1',
    instanceHrid: 'hrid-1',
    copiedItem: {
      barcode: 'BC123',
      effectiveCallNumberComponents: {
        callNumber: 'QC 903 .C55',
      },
    },
  };
  const manualItem = {
    id: 'manual-article',
    backendItemId: 'backend-manual-1',
    title: 'Manual Article',
    authors: 'Manual Author',
    materialType: 'article' as const,
    status: 'draft' as const,
    journalTitle: 'Journal of Tests',
    doi: '10.1000/example',
    issn: '2049-3630',
    eds: {
      dbId: 'synthetic-database',
      an: 'synthetic-an',
      plink: 'https://search.ebscohost.com/record/synthetic',
    },
    url: 'https://example.test/article',
    displayStartDate: '2026-09-08',
    displayEndDate: '2026-10-01',
  };
  const folder = {
    id: 'folder-week-1',
    backendFolderId: 'backend-folder-1',
    title: 'Week 1',
    description: 'Opening week',
    isOpen: true,
    itemIds: [reuseItem.id],
    items: [reuseItem],
  };
  const reserve = {
    id: 'reserve-1',
    courseCode: 'BIO 220',
    courseTitle: 'Ecology',
    section: '01',
    instructors: 'Faculty One',
    term: '2026FA',
    status,
    lastUpdated: '2026-06-24T12:00:00.000Z',
    submissionNotes: 'Please process quickly',
    neededByDate: '2026-08-20',
    courseAssignmentId: 'BIO-220-01-202701',
    academicPeriod: 'AP_202701',
    items: [reuseItem, manualItem],
    folders: [folder],
    layout: [{ kind: 'folder' as const, id: folder.id }, { kind: 'item' as const, id: manualItem.id }],
  };

  return {
    reserve,
    organizedContent: {
      folders: [folder],
      ungroupedItems: [manualItem],
      mixedContent: [
        {
          type: 'folder' as const,
          folder,
          position: 0,
        },
        {
          type: 'item' as const,
          item: manualItem,
          position: 1,
        },
      ],
    },
  };
}

function trackedReserve(status: string, includeUntouchedInvalidItem = false) {
  const { reserve, organizedContent } = buildPayloadContractScenario('submitted');
  const invalidItem: CourseItem = {
    id: 'untouched-invalid',
    backendItemId: '999',
    backendKind: 'new',
    title: '',
    materialType: 'book',
    status: 'pending',
  };
  const initial = adoptSubmittedServerReserve({
    ...reserve,
    status: status as CourseReserve['status'],
    submissionUuid: reserve.id,
    canEdit: true,
    ...(includeUntouchedInvalidItem ? {
      items: [...reserve.items, invalidItem],
      layout: [...reserve.layout, { kind: 'item' as const, id: invalidItem.id }],
    } : {}),
  } as CourseReserve);
  return {
    reserve: {
      ...initial,
      items: initial.items.map((item) => item.id === 'manual-article'
        ? { ...item, title: 'Edited article' }
        : item),
    },
    organizedContent,
  };
}
