import { act, createElement } from 'react';
import { getByRole, waitFor } from '@testing-library/dom';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Toaster, toast } from 'sonner';
import type { CourseReserve } from '@/store/reserve/types';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import { saveSubmittedOperations } from './submittedOperationSave';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const store = vi.hoisted(() => ({
  adoptSavedSubmission: vi.fn(),
  fetchSubmissionDetails: vi.fn(),
  updateReserve: vi.fn(),
  applyLockState: vi.fn(),
}));

vi.mock('@/store/useReserveStore', () => ({ useReserveStore: { getState: () => store } }));
vi.mock('@/store/authStore', () => ({ getAuthHeaders: () => ({ Authorization: 'Bearer synthetic-token' }) }));
vi.mock('@/config/endpoints', () => ({
  API_ENDPOINTS: {
    COURSE_RESERVES: {
      BASE_URL: 'https://api.example.test/backend',
      FACULTY_SUBMISSION_UPDATE: '/faculty-submission/:uuid',
    },
  },
  DEFAULT_CONFIG: { headers: { Accept: 'application/json' }, timeout: 10000, withCredentials: false },
}));

const item = (id: string, backendItemId: string, title: string, isbn?: string) => ({
  id,
  backendItemId,
  backendKind: 'new' as const,
  title,
  materialType: 'book' as const,
  status: 'pending' as const,
  ...(isbn ? { isbn } : {}),
});

function reserve(): CourseReserve {
  return adoptSubmittedServerReserve({
    id: 'submission-1',
    submissionUuid: 'submission-1',
    courseCode: 'BIO 101',
    courseTitle: 'Ecology',
    section: '01',
    instructors: 'Synthetic Faculty',
    term: '2026FA',
    status: 'submitted',
    items: [item('material-new-1', '1', 'Climate systems'), item('material-new-2', '2', 'Legacy item', 'not-an-isbn')],
    folders: [],
    layout: [{ kind: 'item', id: 'material-new-1' }, { kind: 'item', id: 'material-new-2' }],
    lastUpdated: 'Dec 1, 2026',
  });
}

const savedSubmission = {
  submission_uuid: 'submission-1',
  course_code: 'BIO 101',
  course_title: 'Ecology updated',
  faculty_display_name: 'Synthetic Faculty',
  term_code: '2026FA',
  status: 'submitted',
  updated_at: '2026-12-03T12:00:00Z',
  can_edit: true,
  folders: [],
  unfoldered_items: [],
};

let toasterRoot: Root | undefined;
let toasterHost: HTMLDivElement | undefined;

beforeEach(() => {
  Object.values(store).forEach((method) => method.mockReset());
});

function mountToaster() {
  toasterHost = document.createElement('div');
  document.body.appendChild(toasterHost);
  toasterRoot = createRoot(toasterHost);
  act(() => toasterRoot?.render(createElement(Toaster)));
}

afterEach(() => {
  act(() => toast.dismiss());
  if (toasterRoot) act(() => toasterRoot?.unmount());
  toasterHost?.remove();
  toasterRoot = undefined;
  toasterHost = undefined;
  vi.unstubAllGlobals();
});

describe('saveSubmittedOperations', () => {
  it('sends the complete operation payload once, adopts the E4 response, and reports success', async () => {
    mountToaster();
    const original = reserve();
    const edited: CourseReserve = {
      ...original,
      courseTitle: 'Ecology updated',
      items: original.items.map((candidate) => candidate.backendItemId === '1'
        ? { ...candidate, title: 'Climate systems updated' }
        : candidate),
    };
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify(savedSubmission), { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);

    await act(async () => {
      await expect(saveSubmittedOperations(edited)).resolves.toEqual({ success: true, saved: true });
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledWith('https://api.example.test/backend/faculty-submission/submission-1', expect.objectContaining({
      method: 'PUT',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: 'Bearer synthetic-token',
      },
      body: JSON.stringify({
        format: 'faculty-save-operations-v1',
        submission: { course_title: 'Ecology updated' },
        operations: [{
          op: 'change_item',
          kind: 'new',
          id: 1,
          changes: { title: 'Climate systems updated' },
        }],
      }),
    }));
    expect(store.adoptSavedSubmission).toHaveBeenCalledWith('submission-1', savedSubmission);
    expect((await waitFor(() => getByRole(document.body, 'listitem'))).textContent).toContain('Submitted changes saved');
  });

  it('reports when there is nothing to save without sending a request', async () => {
    mountToaster();
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);

    await act(async () => {
      await expect(saveSubmittedOperations(reserve())).resolves.toEqual({ success: true, saved: false });
    });

    expect(fetchMock).not.toHaveBeenCalled();
    expect((await waitFor(() => getByRole(document.body, 'listitem'))).textContent).toContain('There is nothing to save.');
  });

  it('does not resend after an unreadable 2xx response and keeps the local work', async () => {
    mountToaster();
    const local = { ...reserve(), courseTitle: 'Local course title' };
    const fetchMock = vi.fn().mockResolvedValue(new Response('not-json', { status: 200 }));
    store.fetchSubmissionDetails.mockResolvedValue(null);
    vi.stubGlobal('fetch', fetchMock);

    await act(async () => {
      await expect(saveSubmittedOperations(local)).resolves.toMatchObject({ success: false });
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(store.fetchSubmissionDetails).toHaveBeenCalledWith('submission-1', true);
    expect(store.adoptSavedSubmission).not.toHaveBeenCalled();
    expect((await waitFor(() => getByRole(document.body, 'listitem'))).textContent).toContain('The save may have gone through');
  });
});
