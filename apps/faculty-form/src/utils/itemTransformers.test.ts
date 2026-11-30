import { describe, expect, it, vi } from 'vitest';
import { transformItemForEditing, transformItemForSaving } from './itemTransformers';
import { toSubmittedCalendarDate } from '@/handlers/submittedSaveFields';

describe('item transformers', () => {
  it('round-trips legacy attachment metadata with editable bibliographic fields', () => {
    const editedItem = transformItemForEditing({
      id: 'legacy-item',
      materialType: 'article',
      title: 'Legacy article',
      authors: 'Legacy author',
      url: 'https://example.test/article',
      notes: 'Staff note',
      journalTitle: 'Journal of Tests',
      hasAttachment: true,
      attachmentName: 'legacy.pdf',
      attachmentSize: 4096,
      attachmentType: 'application/pdf',
    });

    expect(transformItemForSaving(editedItem)).toMatchObject({
      title: 'Legacy article',
      authors: 'Legacy author',
      url: 'https://example.test/article',
      notes: 'Staff note',
      journalTitle: 'Journal of Tests',
      hasAttachment: true,
      attachmentName: 'legacy.pdf',
      attachmentSize: 4096,
      attachmentType: 'application/pdf',
    });
  });

  it('round-trips date-only and server midnight dates as the same calendar days west of UTC', () => {
    vi.stubEnv('TZ', 'America/Los_Angeles');
    try {
      const editedItem = transformItemForEditing({
        id: 'dated-item',
        materialType: 'article',
        title: 'Synthetic dated article',
        displayStartDate: '2025-01-02',
        displayEndDate: '2025-03-04T00:00:00.000Z',
      });

      expect([
        editedItem.displayStartDate?.getFullYear(),
        (editedItem.displayStartDate?.getMonth() ?? -1) + 1,
        editedItem.displayStartDate?.getDate(),
      ]).toEqual([2025, 1, 2]);
      expect([
        editedItem.displayEndDate?.getFullYear(),
        (editedItem.displayEndDate?.getMonth() ?? -1) + 1,
        editedItem.displayEndDate?.getDate(),
      ]).toEqual([2025, 3, 4]);

      const savedItem = transformItemForSaving(editedItem);
      expect(savedItem.displayStartDate).toBe('2025-01-02T08:00:00.000Z');
      expect(savedItem.displayEndDate).toBe('2025-03-04T08:00:00.000Z');
      expect(toSubmittedCalendarDate(savedItem.displayStartDate)).toBe('2025-01-02');
      expect(toSubmittedCalendarDate(savedItem.displayEndDate)).toBe('2025-03-04');
    } finally {
      vi.unstubAllEnvs();
    }
  });
});
