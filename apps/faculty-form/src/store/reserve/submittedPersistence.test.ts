import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mapSubmissionDetailItem } from './submissionMapping';
import { adoptSubmittedServerReserve } from './submittedEditSession';

type ReserveStore = typeof import('../useReserveStore').useReserveStore;

let store: ReserveStore;

describe('submitted reserve persistence', () => {
  beforeEach(async () => {
    vi.stubGlobal('localStorage', makeLocalStorageMock());
    vi.resetModules();
    store = (await import('../useReserveStore')).useReserveStore;
  });

  afterEach(() => vi.unstubAllGlobals());

  it('persists the submitted baseline beside its reserve in the existing JSON state', () => {
    const reserve = adoptSubmittedServerReserve(mapSubmissionDetailItem({
      submission_uuid: 'submission-persisted',
      course_code: 'BIO 101',
      course_title: 'Biology',
      section: '01',
      faculty_display_name: 'Synthetic Faculty',
      term_code: '2026FA',
      status: 'submitted',
      updated_at: '2026-06-18T12:00:00.000Z',
      can_edit: true,
      folders: [],
      unfoldered_items: [],
    }));
    store.setState({ reserves: [reserve] });

    const persisted = JSON.parse(localStorage.getItem('course-reserves-storage') || '{}');
    const restored = JSON.parse(JSON.stringify(persisted.state.reserves[0]));

    expect(restored.id).toBe(reserve.id);
    expect(restored.submittedBaseline).toEqual(reserve.submittedBaseline);
  });
});

function makeLocalStorageMock() {
  const values: Record<string, string> = {};
  return {
    getItem: (key: string) => values[key] ?? null,
    setItem: (key: string, value: string) => { values[key] = String(value); },
    removeItem: (key: string) => { delete values[key]; },
    clear: () => { Object.keys(values).forEach((key) => delete values[key]); },
    key: (index: number) => Object.keys(values)[index] ?? null,
    get length() { return Object.keys(values).length; },
  };
}
