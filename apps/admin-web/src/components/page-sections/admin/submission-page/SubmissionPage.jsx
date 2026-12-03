import { useEffect, useMemo, useState } from 'react';
import PropTypes from 'prop-types';
import { useSearchParams } from 'react-router-dom';
import ItemList from './ItemList';
import SubmissionPageHeader from './SubmissionPageHeader';
import WorkPane from './WorkPane';
import {
  buildSubmissionItemGroups,
  countReadiness,
  isItemDone,
  submissionItemKey,
} from './submissionPageUtils';

function SubmissionPage({
  submission,
  folders,
  unfolderedItems,
  currentUser,
  onBack,
  onLock,
  onUnlock,
  onChanged,
  linking,
  unlinkedContent,
  renderSelectedItem,
}) {
  const [searchParams, setSearchParams] = useSearchParams();
  const isLinked = submission.linkState === 'linked';
  const groups = useMemo(
    () => buildSubmissionItemGroups(folders, unfolderedItems, submission),
    [folders, submission, unfolderedItems],
  );
  const items = useMemo(() => groups.flatMap((group) => group.items), [groups]);
  const counts = useMemo(() => countReadiness(items), [items]);
  const selectedItem = items.find((item) => submissionItemKey(item) === searchParams.get('item'))
    || items.find((item) => !isItemDone(item))
    || null;
  const selectedItemKey = selectedItem ? submissionItemKey(selectedItem) : null;
  const [mobilePaneOpen, setMobilePaneOpen] = useState(
    () => !isLinked || Boolean(searchParams.get('item')),
  );

  useEffect(() => {
    if (selectedItemKey === searchParams.get('item')) return;

    const nextParams = new URLSearchParams(searchParams);
    if (selectedItemKey) nextParams.set('item', selectedItemKey);
    else nextParams.delete('item');
    setSearchParams(nextParams, { replace: true });
  }, [searchParams, selectedItemKey, setSearchParams]);

  const handleSelect = (item) => {
    const nextParams = new URLSearchParams(searchParams);
    nextParams.set('item', submissionItemKey(item));
    setSearchParams(nextParams);
    setMobilePaneOpen(true);
  };

  return (
    <div className="tw-min-w-0 tw-space-y-3 tw-p-2 sm:tw-p-4">
      <SubmissionPageHeader
        submission={submission}
        counts={counts}
        isLinked={isLinked}
        onBack={onBack}
        onLock={onLock}
        onUnlock={onUnlock}
        linking={linking}
      />
      <div className="tw-grid tw-min-w-0 tw-grid-cols-1 tw-items-start tw-gap-3 lg:tw-grid-cols-[260px_minmax(0,1fr)]" data-testid="submission-workbench-grid">
        <aside
          className={`tw-min-w-0 ${isLinked && mobilePaneOpen ? 'tw-hidden lg:tw-block' : ''} ${isLinked ? '' : 'tw-pointer-events-none tw-rounded-lg tw-bg-muted/30 tw-p-2 tw-saturate-50'}`}
          data-testid="submission-item-list-pane"
        >
          <ItemList
            groups={groups}
            submission={submission}
            currentUser={currentUser}
            selectedItemKey={selectedItemKey}
            disabled={!isLinked}
            onSelect={handleSelect}
            onChanged={onChanged}
          />
        </aside>
        <div className={`tw-min-w-0 ${isLinked && !mobilePaneOpen ? 'tw-hidden lg:tw-block' : ''}`}>
          <WorkPane
            isLinked={isLinked}
            selectedItem={selectedItem}
            onBack={() => setMobilePaneOpen(false)}
            unlinkedContent={unlinkedContent}
          >
            {selectedItem && renderSelectedItem?.(selectedItem)}
          </WorkPane>
        </div>
      </div>
    </div>
  );
}

SubmissionPage.propTypes = {
  submission: PropTypes.object.isRequired,
  folders: PropTypes.arrayOf(PropTypes.object).isRequired,
  unfolderedItems: PropTypes.arrayOf(PropTypes.object).isRequired,
  currentUser: PropTypes.object,
  onBack: PropTypes.func.isRequired,
  onLock: PropTypes.func.isRequired,
  onUnlock: PropTypes.func.isRequired,
  onChanged: PropTypes.func,
  linking: PropTypes.object.isRequired,
  unlinkedContent: PropTypes.node,
  renderSelectedItem: PropTypes.func,
};

export default SubmissionPage;
