import { describe, expect, it } from 'vitest';
import { getSubmittedHeaderChanges } from '@/handlers/submittedSaveFields';
import { buildSubmittedSave } from '@/handlers/submittedSavePayload';
import type { BackendSubmission } from './submissionMapping';
import type { FacultyItemWire } from './facultyItemMapping';
import { mapSubmissionDetailItem } from './submissionMapping';
import type { CourseReserve } from './types';
import {
  adoptSubmittedServerReserve,
  getSubmittedEditStatus,
  getSubmittedSaveStates,
  refreshSubmittedReserve,
} from './submittedEditSession';

describe('submitted edit sessions', () => {
  it('builds B2 save states from the baseline and current reserve content', () => {
    const tracked = adoptSubmittedServerReserve(mappedServer());
    const states = getSubmittedSaveStates(tracked);
    const edited: CourseReserve = {
      ...tracked,
      items: tracked.items.map((item) => item.backendItemId === '11'
        ? { ...item, title: 'Edited title' }
        : item),
    };
    const editedStates = getSubmittedSaveStates(edited);
    const { submittedBaseline: _baseline, ...untracked } = tracked;

    expect(buildSubmittedSave(states.baseline, states.current)).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [],
    });
    expect(buildSubmittedSave(editedStates.baseline, editedStates.current)).toEqual({
      format: 'faculty-save-operations-v1',
      operations: [{ op: 'change_item', kind: 'new', id: 11, changes: { title: 'Edited title' } }],
    });
    expect(() => getSubmittedSaveStates(untracked)).toThrow(/tracked reserve/);
  });

  it('adopts mapped server data and excludes folder expansion from dirty state', () => {
    const server = mappedServer();
    const adopted = adoptSubmittedServerReserve(server);

    expect(adopted.submittedBaseline).toMatchObject({
      version: 1,
      submissionUuid: server.submissionUuid,
      courseTitle: server.courseTitle,
      submissionNotes: server.submissionNotes,
      neededByDate: server.neededByDate,
      folders: [{ backendFolderId: '7', title: 'Week 1', itemIds: ['server-item:new:11'] }],
    });
    expect(adopted.submittedBaseline?.items).toContainEqual(expect.objectContaining({
      backendItemId: '11', title: 'Folder item',
    }));
    expect(getSubmittedEditStatus(adopted)).toEqual({ kind: 'tracked', isDirty: false });
    expect(getSubmittedEditStatus({
      ...adopted,
      folders: adopted.folders.map((folder) => ({ ...folder, isOpen: true })),
    })).toEqual({ kind: 'tracked', isDirty: false });
    expect(getSubmittedEditStatus({
      ...adopted,
      layout: [...adopted.layout].reverse(),
    })).toEqual({ kind: 'tracked', isDirty: true });
    expect(getSubmittedEditStatus({
      ...adopted,
      folders: adopted.folders.map((folder) => ({ ...folder, title: 'Renamed folder' })),
    })).toEqual({ kind: 'tracked', isDirty: true });
    expect(getSubmittedEditStatus({
      ...adopted,
      folders: adopted.folders.map((folder) => ({ ...folder, itemIds: [] })),
    })).toEqual({ kind: 'tracked', isDirty: true });
    expect(getSubmittedEditStatus({
      ...adopted,
      items: adopted.items.map((item) => item.backendItemId === '11'
        ? { ...item, backendItemId: '91' }
        : item),
    })).toEqual({ kind: 'tracked', isDirty: true });
    const cleanRefresh = refreshSubmittedReserve(adopted, mappedServer({ course_title: 'New server title' }));
    expect(cleanRefresh.reserve.courseTitle).toBe('New server title');
    expect(cleanRefresh.reserve.submittedBaseline?.courseTitle).toBe('New server title');
    expect(getSubmittedEditStatus(cleanRefresh.reserve)).toEqual({ kind: 'tracked', isDirty: false });
  });

  it('keeps dirty content and its baseline while refreshing authority by server identity', () => {
    const tracked = adoptSubmittedServerReserve(mappedServer());
    const local: CourseReserve = {
      ...tracked,
      courseTitle: 'Locally changed course',
      submissionNotes: 'Local note',
      items: tracked.items.map((item) => item.backendItemId === '11'
        ? { ...item, title: 'Locally changed item' }
        : item),
    };
    const server = mappedServer({
      course_title: 'Remote course title',
      status: 'complete',
      can_edit: false,
      access: 'proxy',
      proxy_can_edit: false,
      is_locked: true,
      locked_at: '2026-08-02T12:00:00Z',
      locked_by_staff_id: 27,
      lock_reason: 'Staff processing',
      folders: [{
        folder_id: 7,
        name: 'Week 1',
        display_order: 0,
        ambiguous: true,
        items: [backendItem(11, 'Remote item title', 7, {
          status: 'complete',
          locked: true,
          lockReason: 'Item processing',
          canEdit: false,
        })],
      }],
      unfoldered_items: [],
    });

    const result = refreshSubmittedReserve(local, server);
    const item = result.reserve.items.find((current) => current.backendItemId === '11');
    const deletedRemotely = result.reserve.items.find((current) => current.backendItemId === '12');

    expect(result.hasRemoteDataChanged).toBe(true);
    expect(result.reserve.submittedBaseline).toEqual(tracked.submittedBaseline);
    expect(result.reserve.courseTitle).toBe('Locally changed course');
    expect(result.reserve.submissionNotes).toBe('Local note');
    expect(item).toMatchObject({
      title: 'Locally changed item',
      status: 'complete',
      lock: { locked: true, reason: 'Item processing' },
      capabilities: { edit: false, delete: false, move: false, reorder: false },
    });
    expect(deletedRemotely).toMatchObject({ backendItemId: '12', backendKind: 'new' });
    expect(result.reserve.submittedBaseline?.items).toContainEqual(expect.objectContaining({ backendItemId: '12' }));
    expect(result.reserve.folders[0]).toMatchObject({ title: 'Week 1', ambiguous: true });
    expect(result.reserve).toMatchObject({
      status: 'complete',
      isLocked: true,
      lockedBy: '27',
      lockReason: 'Staff processing',
      canEdit: false,
      access: 'proxy',
      proxyCanEdit: false,
    });
  });

  it('returns to a clean comparison after refreshing and undoing local edits', () => {
    const tracked = adoptSubmittedServerReserve(mappedServer());
    const local: CourseReserve = {
      ...tracked,
      courseTitle: 'Local title',
      items: tracked.items.map((item) => item.backendItemId === '11'
        ? { ...item, title: 'Local item title' }
        : item),
    };
    const refreshed = refreshSubmittedReserve(local, mappedServer({ status: 'complete' }));
    const undone: CourseReserve = {
      ...refreshed.reserve,
      courseTitle: tracked.courseTitle,
      items: refreshed.reserve.items.map((item) => item.backendItemId === '11'
        ? { ...item, title: 'Folder item' }
        : item),
    };

    expect(refreshed.reserve.submittedBaseline).toEqual(tracked.submittedBaseline);
    expect(getSubmittedEditStatus(undone)).toEqual({ kind: 'tracked', isDirty: false });
    expect(getSubmittedHeaderChanges(undone.submittedBaseline!, undone)).toEqual({});
  });

  it('preserves JSON reload equivalence and replaces copies without a baseline', () => {
    const tracked = adoptSubmittedServerReserve(mappedServer());
    const reloaded = JSON.parse(JSON.stringify(tracked)) as CourseReserve;
    const server = mappedServer({ course_title: 'Changed on server' });
    const beforeReload = refreshSubmittedReserve({
      ...tracked,
      courseTitle: 'Local title',
    }, server);
    const afterReload = refreshSubmittedReserve({
      ...reloaded,
      courseTitle: 'Local title',
    }, server);
    const { submittedBaseline: _baseline, ...untrackedCopy } = tracked;
    const untrackedResult = refreshSubmittedReserve(untrackedCopy, server);

    expect(getSubmittedEditStatus(reloaded)).toEqual({ kind: 'tracked', isDirty: false });
    expect(JSON.stringify(afterReload)).toBe(JSON.stringify(beforeReload));
    expect(getSubmittedEditStatus(untrackedResult.reserve)).toEqual({ kind: 'tracked', isDirty: false });
    expect(untrackedResult.hasRemoteDataChanged).toBeNull();
    expect(untrackedResult.reserve).toEqual(adoptSubmittedServerReserve(server));
  });
});

function mappedServer(overrides: Partial<BackendSubmission> = {}): CourseReserve {
  return mapSubmissionDetailItem({
    submission_uuid: 'submission-1',
    course_code: 'BIO 101',
    course_title: 'Biology',
    section: '01',
    faculty_display_name: 'Synthetic Faculty',
    term_code: '2026FA',
    status: 'submitted',
    updated_at: '2026-06-18T12:00:00Z',
    submission_notes: 'Starting note',
    needed_by_date: '2026-12-01',
    can_edit: true,
    access: 'owner',
    proxy_can_edit: true,
    is_locked: false,
    folders: [{
      folder_id: 7,
      name: 'Week 1',
      display_order: 0,
      ambiguous: false,
      items: [backendItem(11, 'Folder item', 7)],
    }],
    unfoldered_items: [backendItem(12, 'Root item', null)],
    ...overrides,
  });
}

function backendItem(
  id: number,
  title: string,
  folderId: number | null,
  options: { status?: string; locked?: boolean; lockReason?: string; canEdit?: boolean } = {},
): FacultyItemWire {
  const editable = options.canEdit ?? true;
  return {
    kind: 'new',
    id,
    folder_id: folderId,
    folder_name: folderId === null ? null : 'Week 1',
    position: folderId === null ? null : 0,
    display_order: folderId === null ? id - 10 : 0,
    is_reuse: false,
    status: options.status ?? 'draft',
    title,
    journalTitle: null,
    material_type: 'book',
    assignedPages: null,
    faculty_notes: null,
    barcode: null,
    call_number: null,
    eds: null,
    source_resource_id: null,
    source_folio_instance_id: null,
    instance_id: null,
    holdings_id: null,
    temporary_location: null,
    permanent_location: null,
    lock: {
      locked: options.locked ?? false,
      kind: options.locked ? 'item_locked' : null,
      reason: options.lockReason ?? null,
    },
    capabilities: { edit: editable, delete: editable, move: editable, reorder: editable },
    authors: null,
    publisher: null,
    publicationYear: null,
    isbn: null,
    issn: null,
    doi: null,
    edition: null,
    oclcNumber: null,
    volume: null,
    issue: null,
    pages: null,
    url: null,
    displayStartDate: null,
    displayEndDate: null,
    instance_hrid: null,
    chapter_title: null,
    copy: null,
    temporary_location_id: null,
    permanent_location_id: null,
  };
}
