import type { CourseItem, CourseReserve } from '@/store/reserve/types';
import { transformItemForBackend } from './submissionResourcePayload';
import type {
  SubmittedSaveCreateItemData,
  SubmittedSaveHeaderChanges,
  SubmittedSaveItemChanges,
  SubmittedSavePriority,
} from './submittedSaveTypes';

export const SUBMITTED_EDITABLE_ITEM_FIELDS = {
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
} as const satisfies Partial<Record<keyof CourseItem, keyof SubmittedSaveItemChanges>>;

type EditableCourseItemField = keyof typeof SUBMITTED_EDITABLE_ITEM_FIELDS;
type EditableWireField = (typeof SUBMITTED_EDITABLE_ITEM_FIELDS)[EditableCourseItemField];

function invalidDate(): never {
  throw new RangeError('Invalid submitted date');
}

function isValidCalendarDate(value: string) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return false;
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const leapYear = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
  const daysInMonth = [31, leapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
  return month >= 1 && month <= 12 && day >= 1 && day <= daysInMonth[month - 1];
}

export function toSubmittedCalendarDate(value: string | null | undefined): string | null {
  if (value == null) return null;
  if (isValidCalendarDate(value)) return value;

  const instant = /^(\d{4}-\d{2}-\d{2})T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i;
  const match = instant.exec(value);
  if (!match || !isValidCalendarDate(match[1])) return invalidDate();

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return invalidDate();
  const calendarYear = date.getFullYear();
  if (calendarYear < 0 || calendarYear > 9999) return invalidDate();
  const year = String(calendarYear).padStart(4, '0');
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function isDateField(field: EditableCourseItemField) {
  return field === 'displayStartDate' || field === 'displayEndDate';
}

function normalizedItemValue(field: EditableCourseItemField, value: unknown) {
  if (isDateField(field)) return toSubmittedCalendarDate(value as string | null | undefined);
  if (field !== 'title' && field !== 'materialType' && (value == null || value === '')) return null;
  return value;
}

export function getSubmittedItemChanges(baseline: CourseItem, current: CourseItem): SubmittedSaveItemChanges {
  const changes: SubmittedSaveItemChanges = {};
  const entries = Object.entries(SUBMITTED_EDITABLE_ITEM_FIELDS) as [EditableCourseItemField, EditableWireField][];

  for (const [courseField, wireField] of entries) {
    const previousValue = normalizedItemValue(courseField, baseline[courseField]);
    const currentValue = normalizedItemValue(courseField, current[courseField]);
    if (!Object.is(previousValue, currentValue)) {
      Object.assign(changes, { [wireField]: currentValue });
    }
  }

  return changes;
}

export function getSubmittedHeaderChanges(
  baseline: Pick<CourseReserve, 'courseTitle' | 'submissionNotes' | 'neededByDate'>,
  current: Pick<CourseReserve, 'courseTitle' | 'submissionNotes' | 'neededByDate'>,
): SubmittedSaveHeaderChanges {
  const changes: SubmittedSaveHeaderChanges = {};
  if (!Object.is(baseline.courseTitle, current.courseTitle)) changes.course_title = current.courseTitle;

  const baselineNotes = baseline.submissionNotes == null || baseline.submissionNotes === '' ? null : baseline.submissionNotes;
  const currentNotes = current.submissionNotes == null || current.submissionNotes === '' ? null : current.submissionNotes;
  if (!Object.is(baselineNotes, currentNotes)) changes.submission_notes = currentNotes;

  const baselineDate = toSubmittedCalendarDate(baseline.neededByDate);
  const currentDate = toSubmittedCalendarDate(current.neededByDate);
  if (!Object.is(baselineDate, currentDate)) changes.needed_by_date = currentDate;

  return changes;
}

export function createSubmittedItemData(
  item: CourseItem,
  displayOrder: number,
  folderName?: string,
): SubmittedSaveCreateItemData {
  const transformed = transformItemForBackend(item, displayOrder, folderName);
  const data = transformed.resource_data;

  return {
    title: data.title,
    material_type: data.materialType,
    authors: data.authors ?? null,
    publisher: data.publisher ?? null,
    publicationYear: data.publicationYear ?? null,
    isbn: data.isbn ?? null,
    issn: data.issn ?? null,
    doi: data.doi ?? null,
    edition: data.edition ?? null,
    oclcNumber: data.oclcNumber ?? null,
    journalTitle: data.journalTitle ?? null,
    volume: data.volume ?? null,
    issue: data.issue ?? null,
    pages: data.pages ?? null,
    url: data.url ?? null,
    displayStartDate: toSubmittedCalendarDate(data.displayStartDate),
    displayEndDate: toSubmittedCalendarDate(data.displayEndDate),
    assignedPages: transformed.assignedPages,
    faculty_notes: transformed.faculty_notes,
    is_reuse: transformed.is_reuse,
    priority: transformed.priority as SubmittedSavePriority,
    barcode: transformed.source_barcode,
    call_number: transformed.source_call_number,
    source_resource_id: transformed.source_resource_id,
    source_folio_instance_id: transformed.source_folio_instance_id,
    instance_id: data.instanceId ?? null,
    instance_hrid: data.instanceHrid ?? null,
    holdings_id: data.holdingsId ?? null,
    chapter_title: data.chapterTitle ?? null,
    copy: data.copy ?? null,
    temporary_location_id: data.temporaryLocationId ?? null,
    permanent_location_id: data.permanentLocationId ?? null,
    eds: {
      dbId: data.eds?.dbId ?? null,
      an: data.eds?.an ?? null,
      plink: data.eds?.plink ?? null,
    },
    temporary_location: {
      id: data.temporaryLocationObject?.id ?? null,
      name: data.temporaryLocationObject?.name ?? null,
      code: data.temporaryLocationObject?.code ?? null,
    },
    permanent_location: {
      id: data.permanentLocationObject?.id ?? null,
      name: data.permanentLocationObject?.name ?? null,
      code: data.permanentLocationObject?.code ?? null,
    },
  };
}
