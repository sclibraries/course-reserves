import { formatSubmissionClaimItems } from '../../../../services/admin/workflowClaims/claimsFormatters';
import { CircleCheck, CircleDashed, CircleHelp, CircleX } from 'lucide-react';

const DONE_STATUSES = new Set(['complete', 'unavailable', 'withdrawn']);
const READINESS_PRESENTATIONS = {
  ready: {
    label: 'Ready', Icon: CircleCheck, variant: 'outline',
    className: 'tw-bg-status-complete/15 tw-text-status-complete-fg',
  },
  in_progress: {
    label: 'In progress', Icon: CircleDashed, variant: 'outline',
    className: 'tw-bg-status-review/15 tw-text-status-review-fg',
  },
  missing: {
    label: 'Missing', Icon: CircleX, variant: 'outline',
    className: 'tw-bg-status-canceled/15 tw-text-status-canceled-fg',
  },
  unknown: {
    label: 'Unknown', Icon: CircleHelp, variant: 'outline',
    className: 'tw-bg-status-draft/15 tw-text-status-draft-fg',
  },
};
const READINESS_STATES = new Set(Object.keys(READINESS_PRESENTATIONS));
const NOT_READY_STATES = new Set(['missing', 'unknown']);
export const READINESS_STATUSES = Object.keys(READINESS_PRESENTATIONS);
export const READINESS_LABELS = Object.fromEntries(
  Object.entries(READINESS_PRESENTATIONS).map(([status, presentation]) => [status, presentation.label]),
);
export const READINESS_VARIANTS = Object.fromEntries(
  Object.entries(READINESS_PRESENTATIONS).map(([status, presentation]) => [status, presentation.variant]),
);

export function submissionItemKey(item) {
  return `${item.kind || (item.isReuse ? 'reuse' : 'new')}/${item.id}`;
}

function folderOrder(folder, index) {
  const positions = folder.items.map((item) => Number(item.displayOrder)).filter(Number.isFinite);
  return positions.length ? Math.min(...positions) : Number.MAX_SAFE_INTEGER + index;
}

export function isItemDone(item) {
  return Boolean(item.finish_state) || DONE_STATUSES.has(item.status);
}

export function getReadinessStatus(item) {
  return READINESS_STATES.has(item.readiness) ? item.readiness : 'unknown';
}

export function getReadinessPresentation(itemOrStatus) {
  const status = typeof itemOrStatus === 'string' && READINESS_STATES.has(itemOrStatus)
    ? itemOrStatus
    : getReadinessStatus(itemOrStatus);
  return { status, ...READINESS_PRESENTATIONS[status] };
}

export function getReadinessLabel(status) {
  return getReadinessPresentation(status).label;
}

export function countReadiness(items) {
  return items.reduce((counts, item) => {
    counts[getReadinessStatus(item)] += 1;
    return counts;
  }, { total: items.length, ready: 0, in_progress: 0, missing: 0, unknown: 0 });
}

export function filterNotReadyItems(items) {
  return items.filter((item) => NOT_READY_STATES.has(getReadinessStatus(item)));
}

export function isItemClaimedByCurrentUser(item, currentUser) {
  return Boolean(currentUser?.username && item.claimed_by === currentUser.username);
}

export function getClaimBadge(item, currentUser) {
  if (isItemDone(item)) return { label: 'Done', variant: 'secondary' };
  if (isItemClaimedByCurrentUser(item, currentUser)) return { label: 'You', variant: 'default' };
  if (item.claimed_by) {
    return { label: item.claimed_by_display || item.claimed_by, variant: 'outline' };
  }
  if (item.assigned_group?.name) return { label: item.assigned_group.name, variant: 'secondary' };
  return { label: 'Unclaimed', variant: 'outline' };
}

export function getClaimLineLabel(item, claim) {
  if (claim.label === 'You') return 'Claimed by you';
  if (claim.label === 'Unclaimed') return 'Unclaimed';
  if (claim.label === 'Done') return 'Done';
  if (item.claimed_by) return `Claimed by ${claim.label}`;
  if (item.assigned_group?.name) return `Assigned to ${claim.label}`;
  return claim.label;
}

export function buildSubmissionItemGroups(folders = [], unfolderedItems = [], submission = {}) {
  const items = [...folders.flatMap((folder) => folder.items), ...unfolderedItems];
  const claimsByItem = new Map(
    formatSubmissionClaimItems(items, submission).map((item) => [submissionItemKey(item), item]),
  );
  const withClaim = (item) => ({ ...item, ...claimsByItem.get(submissionItemKey(item)) });
  const orderedFolders = folders
    .map((folder, index) => ({ ...folder, order: folderOrder(folder, index), index }))
    .sort((left, right) => left.order - right.order || left.index - right.index);
  const groups = orderedFolders.map((folder) => ({
    name: folder.name,
    items: folder.items.map(withClaim),
  }));

  if (unfolderedItems.length) {
    groups.push({ name: 'Not in a folder', items: unfolderedItems.map(withClaim) });
  }
  return groups;
}

export function countSubmissionItems(items) {
  const done = items.filter(isItemDone).length;
  const inProgress = items.filter((item) => !isItemDone(item) && item.status === 'in_progress').length;
  return { total: items.length, todo: items.length - done - inProgress, inProgress, done };
}

export function filterSubmissionItems(items, filter, currentUser) {
  if (filter === 'mine') return items.filter((item) => isItemClaimedByCurrentUser(item, currentUser));
  if (filter === 'unclaimed') {
    return items.filter((item) => !isItemDone(item) && !item.claimed_by && !item.assigned_group);
  }
  if (filter === 'done') return items.filter(isItemDone);
  return items;
}
