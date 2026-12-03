import { act, createElement } from 'react';
import { getAllByRole, getByRole, waitFor } from '@testing-library/dom';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Toaster, toast } from 'sonner';
import type { CourseReserve } from '@/store/reserve/types';
import { adoptSubmittedServerReserve } from '@/store/reserve/submittedEditSession';
import { getSubmittedOperationErrorRule, handleSubmittedOperationError } from './submittedOperationErrors';
import { saveSubmittedOperations } from './submittedOperationSave';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const store = vi.hoisted(() => ({
  fetchSubmissionDetails: vi.fn(),
  updateReserve: vi.fn(),
  adoptSavedSubmission: vi.fn(),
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

const item = (id: string, backendItemId: string, title: string) => ({
  id,
  backendItemId,
  backendKind: 'new' as const,
  title,
  materialType: 'book' as const,
  status: 'pending' as const,
});

function reserve(title = 'Server title'): CourseReserve {
  return adoptSubmittedServerReserve({
    id: 'submission-1',
    submissionUuid: 'submission-1',
    courseCode: 'BIO 101',
    courseTitle: 'Ecology',
    section: '01',
    instructors: 'Synthetic Faculty',
    term: '2026FA',
    status: 'submitted',
    items: [item('material-new-1', '1', title)],
    folders: [],
    layout: [{ kind: 'item', id: 'material-new-1' }],
    lastUpdated: 'Dec 1, 2026',
  });
}

function conflictResponse(errorCode: 'item_locked' | 'order_stale') {
  return new Response(JSON.stringify({
    error_code: errorCode,
    message: 'Synthetic server detail',
    reference: 'synthetic-ref-42',
    ...(errorCode === 'item_locked' ? {
      conflicts: [{ kind: 'new', id: 1, title: 'Server title', reason: 'edit', lock: 'review' }],
      folder_conflicts: [],
    } : {}),
  }), { status: 409 });
}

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

describe('submitted operation error mapping', () => {
  it.each([
    [409, 'item_locked', 'recover', undefined],
    [409, 'order_stale', 'recover', undefined],
    [409, 'save_contention', 'keep', undefined],
    [409, 'folder_ambiguous', 'folder-name', 'The library needs to tidy this folder. To change it, send a message.'],
    [409, 'folder_name_shared', 'folder-name', "This folder can't be renamed or deleted because its name is shared. To change it, send a message."],
    [422, 'folder_name_taken', 'folder-name', 'A folder already uses that name. Choose another folder name.'],
    [422, 'unknown_folder', 'refresh', undefined],
    [422, 'item_read_only', 'refresh', undefined],
    [422, 'duplicate_reference', 'refresh', undefined],
    [422, 'payload_format', 'refresh', undefined],
    [404, 'item_not_found', 'keep', undefined],
    [423, undefined, 'locked', undefined],
    [400, undefined, 'refresh-access', undefined],
    [500, 'unexpected_code', 'generic', undefined],
  ] as const)('maps %s %s to the %s action', (status, code, action, expectedMessage) => {
    const rule = getSubmittedOperationErrorRule(status, code);
    expect(rule.action).toBe(action);
    if (rule.action === 'locked') {
      expect(rule).toEqual({ action: 'locked' });
    } else {
      expect(rule.message).toBeTruthy();
      if (expectedMessage) expect(rule.message).toBe(expectedMessage);
    }
  });

  it('returns the safe plain error shown by the submitted save toast', async () => {
    mountToaster();
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({
      error_code: 'save_contention',
      message: 'Synthetic server detail',
      reference: 'synthetic-ref-42',
    }), { status: 409 }));
    vi.stubGlobal('fetch', fetchMock);
    const local = { ...reserve(), courseTitle: 'Ecology updated' };
    let result: Awaited<ReturnType<typeof saveSubmittedOperations>> | undefined;

    await act(async () => {
      result = await saveSubmittedOperations(local);
    });
    const returnedMessage = result?.success === false ? result.message : '';

    expect(result).toEqual({
      success: false,
      message: 'Items kept changing. Your changes are still here; try saving again.',
    });
    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.querySelector('[data-title]')?.textContent).toBe(returnedMessage);
    expect(toastNode.textContent).toContain('Reference: synthetic-ref-42');
    expect(getAllByRole(document.body, 'listitem')).toHaveLength(1);
  });

  it('fetches the server copy, recovers D1 edits, and shows the restored title and reference by role', async () => {
    mountToaster();
    const localServer = reserve();
    const local: CourseReserve = {
      ...localServer,
      items: [{ ...localServer.items[0], title: 'Local edit' }],
    };
    const server = reserve('Server title');
    store.fetchSubmissionDetails.mockImplementation(async (_id, _silent, options) => {
      options.onServerReserveFetched(server);
      return server;
    });

    let returnedMessage = '';
    await act(async () => {
      returnedMessage = await handleSubmittedOperationError(conflictResponse('item_locked'), local);
    });

    expect(store.fetchSubmissionDetails).toHaveBeenCalledWith('submission-1', true, expect.objectContaining({
      onServerReserveFetched: expect.any(Function),
    }));
    expect(store.updateReserve).toHaveBeenCalledWith('submission-1', expect.objectContaining({
      items: [expect.objectContaining({ title: 'Server title' })],
      submittedBaseline: expect.any(Object),
    }));
    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.textContent).toContain('Server title');
    expect(toastNode.textContent).toContain('Reference: synthetic-ref-42');
    expect(toastNode.querySelector('[data-title]')?.textContent).toBe(returnedMessage);
    expect(returnedMessage).toContain('Restored: item "Server title"');
    expect(getAllByRole(document.body, 'listitem')).toHaveLength(1);
  });

  it('keeps local work and reports when the recovery read fails', async () => {
    mountToaster();
    store.fetchSubmissionDetails.mockResolvedValue(null);

    await act(async () => handleSubmittedOperationError(conflictResponse('order_stale'), reserve()));

    const toastNode = await waitFor(() => getByRole(document.body, 'listitem'));
    expect(toastNode.textContent).toContain("Couldn't restore changes");
    expect(toastNode.textContent).toContain('local work is still here');
    expect(toastNode.textContent).toContain('Reference: synthetic-ref-42');
    expect(store.updateReserve).not.toHaveBeenCalled();
  });
});
