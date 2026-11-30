import { describe, expect, it, vi } from 'vitest';
import type { CourseItem, CourseReserve } from '@/store/reserve/types';
import {
  createSubmittedItemData,
  getSubmittedHeaderChanges,
  getSubmittedItemChanges,
  toSubmittedCalendarDate,
} from './submittedSaveFields';

const expectedEditableFields = {
  title: 'title',
  materialType: 'material_type',
  authors: 'authors',
  publisher: 'publisher',
  publicationYear: 'publicationYear',
  isbn: 'isbn',
  issn: 'issn',
  doi: 'doi',
  edition: 'edition',
  oclcNumber: 'oclcNumber',
  journalTitle: 'journalTitle',
  volume: 'volume',
  issue: 'issue',
  pages: 'pages',
  url: 'url',
  displayStartDate: 'displayStartDate',
  displayEndDate: 'displayEndDate',
  assignedPages: 'assignedPages',
  notes: 'faculty_notes',
} as const;

const editableFieldCases = Object.entries(expectedEditableFields) as [keyof typeof expectedEditableFields, (typeof expectedEditableFields)[keyof typeof expectedEditableFields]][];

function item(overrides: Partial<CourseItem> = {}): CourseItem {
  return {
    id: 'material-new-1',
    title: 'Synthetic title',
    materialType: 'book',
    status: 'pending',
    ...overrides,
  };
}

function reserveHeaders(
  overrides: Partial<Pick<CourseReserve, 'courseTitle' | 'submissionNotes' | 'neededByDate'>> = {},
): Pick<CourseReserve, 'courseTitle' | 'submissionNotes' | 'neededByDate'> {
  return {
    courseTitle: 'Synthetic course',
    submissionNotes: null,
    neededByDate: null,
    ...overrides,
  };
}

describe('submitted save field projections', () => {
  it.each(editableFieldCases)('maps %s to %s for changes', (courseField, wireField) => {
    const value = courseField === 'materialType'
      ? 'article'
      : courseField === 'displayStartDate' || courseField === 'displayEndDate'
        ? '2027-01-02'
        : `Changed ${courseField}`;
    const current = { ...item(), [courseField]: value } as CourseItem;

    expect(getSubmittedItemChanges(item(), current)).toEqual({ [wireField]: value });
  });

  it('normalizes date instants using local calendar parts and passes date-only values through', () => {
    vi.stubEnv('TZ', 'America/Los_Angeles');
    try {
      expect(toSubmittedCalendarDate('2025-01-02T01:00:00.000Z')).toBe('2025-01-01');
      expect(toSubmittedCalendarDate('2025-01-02')).toBe('2025-01-02');
      expect(() => toSubmittedCalendarDate('2025-02-30')).toThrow(RangeError);
      expect(() => toSubmittedCalendarDate('not-a-date')).toThrow(RangeError);
    } finally {
      vi.unstubAllEnvs();
    }
  });

  it('skips unchanged malformed stored dates before normalization', () => {
    const baseline = item({ displayStartDate: 'stored-invalid-date' });
    expect(getSubmittedItemChanges(baseline, item({ displayStartDate: 'stored-invalid-date' }))).toEqual({});
    expect(getSubmittedItemChanges(
      baseline,
      item({ displayStartDate: 'stored-invalid-date', title: 'Changed title' }),
    )).toEqual({ title: 'Changed title' });

    const headers = reserveHeaders({ neededByDate: 'stored-invalid-date' });
    expect(getSubmittedHeaderChanges(headers, headers)).toEqual({});
    expect(getSubmittedHeaderChanges(headers, { ...headers, courseTitle: 'Changed course' }))
      .toEqual({ course_title: 'Changed course' });
  });

  it('treats an unreadable stored date as changed when the user replaces it', () => {
    expect(getSubmittedItemChanges(
      item({ displayStartDate: 'stored-invalid-date' }),
      item({ displayStartDate: '2027-02-03' }),
    )).toEqual({ displayStartDate: '2027-02-03' });
    expect(getSubmittedItemChanges(
      item({ displayEndDate: 'stored-invalid-date' }),
      { ...item(), displayEndDate: null } as unknown as CourseItem,
    )).toEqual({ displayEndDate: null });

    const headers = reserveHeaders({ neededByDate: 'stored-invalid-date' });
    expect(getSubmittedHeaderChanges(headers, { ...headers, neededByDate: '2027-02-03' }))
      .toEqual({ needed_by_date: '2027-02-03' });
    expect(getSubmittedHeaderChanges(headers, { ...headers, neededByDate: null }))
      .toEqual({ needed_by_date: null });
  });

  it('treats optional null, absent and blank values as equal, and emits null for a clear', () => {
    const absent = item();
    const blank = item({ notes: '' });
    const nullNotes = { ...item(), notes: null } as unknown as CourseItem;
    expect(getSubmittedItemChanges(absent, blank)).toEqual({});
    expect(getSubmittedItemChanges(blank, nullNotes)).toEqual({});
    expect(getSubmittedItemChanges(item({ notes: 'Old note' }), blank)).toEqual({ faculty_notes: null });

    expect(getSubmittedHeaderChanges(
      reserveHeaders({ submissionNotes: null }),
      reserveHeaders({ submissionNotes: '' }),
    )).toEqual({});
    expect(getSubmittedHeaderChanges(
      reserveHeaders({ submissionNotes: 'Old note' }),
      reserveHeaders({ submissionNotes: null }),
    )).toEqual({ submission_notes: null });
    expect(getSubmittedItemChanges(
      item({ displayStartDate: '2025-01-01' }),
      { ...item(), displayStartDate: null } as unknown as CourseItem,
    )).toEqual({ displayStartDate: null });
    expect(getSubmittedHeaderChanges(
      reserveHeaders({ neededByDate: '2025-01-01' }),
      reserveHeaders({ neededByDate: null }),
    )).toEqual({ needed_by_date: null });
  });

  it('returns no fields for an unchanged item and only the OCLC field for an OCLC-only edit', () => {
    expect(getSubmittedItemChanges(item(), item())).toEqual({});
    expect(getSubmittedItemChanges(
      item({ materialType: 'other' }),
      item({ materialType: 'other' }),
    )).toEqual({});
    expect(getSubmittedItemChanges(
      item({
        materialType: 'other',
        isReuse: false,
        barcode: 'old-barcode',
        callNumber: 'old-call-number',
        eds: { dbId: 'old-db', an: 'old-an' },
        sourceResourceId: 'old-resource',
        sourceFolioInstanceId: 'old-folio-instance',
        instanceId: 'old-instance',
        instanceHrid: 'old-hrid',
        holdingsId: 'old-holdings',
        temporaryLocationId: 'old-location',
        temporaryLocationObject: { id: 'old-location', name: 'Old', code: 'OLD' },
      }),
      item({
        materialType: 'other',
        isReuse: true,
        barcode: 'new-barcode',
        callNumber: 'new-call-number',
        eds: { dbId: 'new-db', an: 'new-an' },
        sourceResourceId: 'new-resource',
        sourceFolioInstanceId: 'new-folio-instance',
        instanceId: 'new-instance',
        instanceHrid: 'new-hrid',
        holdingsId: 'new-holdings',
        temporaryLocationId: 'new-location',
        temporaryLocationObject: { id: 'new-location', name: 'New', code: 'NEW' },
      }),
    )).toEqual({});
    expect(getSubmittedItemChanges(
      item({ oclcNumber: 'old-oclc' }),
      item({ oclcNumber: 'new-oclc' }),
    )).toEqual({ oclcNumber: 'new-oclc' });
  });

  it('keeps invalid required edits for caller validation instead of treating them as clears', () => {
    expect(getSubmittedItemChanges(item(), item({ title: '' }))).toEqual({ title: '' });
    const invalidType = { ...item(), materialType: 'unsupported' as CourseItem['materialType'] };
    expect(getSubmittedItemChanges(item(), invalidType)).toEqual({ material_type: 'unsupported' });
  });

  it('projects only changed submission headers', () => {
    expect(getSubmittedHeaderChanges(
      reserveHeaders({ courseTitle: 'Old title', submissionNotes: 'Old notes', neededByDate: '2027-01-01' }),
      reserveHeaders({ courseTitle: 'New title', submissionNotes: 'New notes', neededByDate: '2027-02-03' }),
    )).toEqual({
      course_title: 'New title',
      submission_notes: 'New notes',
      needed_by_date: '2027-02-03',
    });
    expect(getSubmittedHeaderChanges(reserveHeaders(), reserveHeaders())).toEqual({});
  });

  it('projects a physical EDS create as the complete G allowlist', () => {
    const physicalEdsItem = item({
      isReuse: false,
      authors: 'Synthetic Author',
      publisher: 'Synthetic Press',
      publicationYear: '2026',
      isbn: '9780000000002',
      issn: '1234-5678',
      doi: '10.0000/synthetic',
      edition: '2',
      oclcNumber: 'oclc-123',
      journalTitle: 'Synthetic Journal',
      volume: '4',
      issue: '2',
      pages: '10-20',
      assignedPages: '12-15',
      url: 'https://example.test/article',
      displayStartDate: '2027-01-02',
      displayEndDate: '2027-02-03T08:00:00.000Z',
      notes: 'Faculty note',
      status: 'needs-review',
      barcode: 'synthetic-barcode',
      callNumber: 'QA76.9.S96',
      sourceResourceId: 'source-resource',
      sourceFolioInstanceId: 'source-instance',
      instanceId: 'instance-id',
      instanceHrid: 'instance-hrid',
      holdingsId: 'holdings-id',
      chapterTitle: 'Chapter title',
      copy: '2',
      temporaryLocationId: 'temporary-id',
      temporaryLocationObject: { id: 'temporary-id', name: 'Synthetic Stacks', code: 'SYN' },
      eds: { dbId: 'synthetic-db', an: 'synthetic-an' },
      copiedItem: { title: 'Do not copy this metadata' },
      libraryNotes: 'Internal only',
      hasAttachment: true,
      attachmentName: 'synthetic.pdf',
    });

    expect(createSubmittedItemData(physicalEdsItem)).toEqual({
      title: 'Synthetic title',
      material_type: 'book',
      authors: 'Synthetic Author',
      publisher: 'Synthetic Press',
      publicationYear: '2026',
      isbn: '9780000000002',
      issn: '1234-5678',
      doi: '10.0000/synthetic',
      edition: '2',
      oclcNumber: 'oclc-123',
      journalTitle: 'Synthetic Journal',
      volume: '4',
      issue: '2',
      pages: '10-20',
      url: 'https://example.test/article',
      displayStartDate: '2027-01-02',
      displayEndDate: '2027-02-03',
      assignedPages: '12-15',
      faculty_notes: 'Faculty note',
      is_reuse: false,
      priority: 'high',
      barcode: 'synthetic-barcode',
      call_number: 'QA76.9.S96',
      source_resource_id: 'source-resource',
      source_folio_instance_id: 'source-instance',
      instance_id: 'instance-id',
      instance_hrid: 'instance-hrid',
      holdings_id: 'holdings-id',
      chapter_title: 'Chapter title',
      copy: '2',
      temporary_location_id: 'temporary-id',
      permanent_location_id: null,
      eds: { dbId: 'synthetic-db', an: 'synthetic-an', plink: null },
      temporary_location: { id: 'temporary-id', name: 'Synthetic Stacks', code: 'SYN' },
      permanent_location: null,
    });
  });

  it('uses null for absent EDS and location objects on create', () => {
    const created = createSubmittedItemData(item());
    expect(created.eds).toBeNull();
    expect(created.temporary_location).toBeNull();
    expect(created.permanent_location).toBeNull();
  });
});
