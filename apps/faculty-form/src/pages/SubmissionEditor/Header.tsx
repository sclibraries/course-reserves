import { useNavigate } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { StatusBadge } from '@/components/StatusBadge';
import { ArrowLeft, Copy } from 'lucide-react';
import { notify } from '@/services/notify';
import { useSubmissionEditorContext } from './SubmissionEditorContext';

function formatSaveTime(date: Date): string {
  const now = new Date();
  const diffMs = now.getTime() - date.getTime();
  const diffSecs = Math.floor(diffMs / 1000);
  const diffMins = Math.floor(diffSecs / 60);

  if (diffSecs < 10) {
    return 'just now';
  } else if (diffSecs < 60) {
    return `${diffSecs}s ago`;
  } else if (diffMins < 60) {
    return `${diffMins}m ago`;
  } else {
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
}

export default function Header() {
  const navigate = useNavigate();
  const {
    reserve,
    id,
    isEditingSubmission,
    hasPreviousOffering,
    isReadOnly,
    submittedEditNotice,
    submittedEditLoadError,
    retrySubmittedEditLoad,
    saveDraft,
    isSaving,
    hasUnsavedChanges,
    lastSaveTime,
    saveError,
    saveStatus,
    submissionHandlers,
    submitButtonRef,
    backButtonRef,
  } = useSubmissionEditorContext();

  const handleSubmit = () => {
    if (isEditingSubmission && !hasUnsavedChanges) {
      notify.info('No changes to save');
      return;
    }
    submissionHandlers.handleSubmit();
  };

  return (
    <header className="border-b bg-card">
      <div className="container mx-auto px-4 sm:px-6 lg:px-8">
        <div className="flex min-h-16 flex-wrap items-center justify-between gap-x-4 gap-y-2 py-2">
          <div className="flex min-w-0 flex-wrap items-center gap-2">
            <Button ref={backButtonRef} variant="ghost" size="icon" aria-label="Back to dashboard" onClick={() => navigate('/')}>
              <ArrowLeft className="h-4 w-4" />
            </Button>
            <div className="min-w-0">
              <div className="flex min-w-0 flex-wrap items-center gap-2">
                <span className="text-sm text-muted-foreground">My Course Reserves /</span>
                <span className="min-w-0 break-words font-semibold">
                  {reserve.courseCode} ({reserve.term})
                </span>
                {isEditingSubmission && (
                  <Badge variant="secondary" className="ml-2">
                    Editing Submission
                  </Badge>
                )}
              </div>
            </div>
          </div>
          <div className="flex min-w-0 flex-wrap items-center gap-2">
            <StatusBadge status="draft" />
            {(saveStatus === 'saving' || saveStatus === 'saved' || hasUnsavedChanges) && (
              <span role="status" className="text-xs text-muted-foreground">
                {isSaving ? 'Saving...' : saveStatus === 'saved'
                  ? (lastSaveTime ? `Saved ${formatSaveTime(lastSaveTime)}` : 'Saved')
                  : hasUnsavedChanges ? 'Unsaved changes' : ''}
              </span>
            )}
            {(saveStatus === 'retrying' || saveStatus === 'error') && (
              <span className="text-xs text-destructive">
                {saveError || 'Not saved - retrying'}
              </span>
            )}
            {!isEditingSubmission && (
              <Button variant="ghost" onClick={saveDraft} disabled={isSaving || isReadOnly}>
                {isSaving ? 'Saving...' : 'Save Draft'}
              </Button>
            )}
            {!isEditingSubmission && hasPreviousOffering && (
              <Button
                variant="secondary"
                className="bg-amber-500/90 hover:bg-amber-500 text-white"
                onClick={() => navigate(`/submission/${id}/edit/add?tab=reuse&course=last`)}
                disabled={isReadOnly}
                title="Choose the materials from your previous course"
              >
                <Copy className="mr-2 h-4 w-4" />
                Reuse last time’s list
              </Button>
            )}
            <Button ref={submitButtonRef} onClick={handleSubmit} disabled={isReadOnly}>
              {isEditingSubmission ? 'Update Submission' : 'Submit to Library'}
            </Button>
          </div>
          {submittedEditNotice && (
            <div
              role="status"
              data-testid="submitted-edit-notice"
              className="mt-2 min-w-0 break-words rounded-md border bg-muted px-4 py-3 text-sm text-foreground"
            >
              Older unsaved changes from this browser weren't kept.
            </div>
          )}
          {submittedEditLoadError && (
            <div role="alert" className="mt-2 flex min-w-0 flex-wrap items-center gap-3 rounded-md border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-foreground">
              <p className="min-w-0 flex-1 break-words">
                This submission couldn't be reloaded. It remains read-only until it can be loaded.
              </p>
              <Button variant="outline" size="sm" onClick={retrySubmittedEditLoad}>
                Retry
              </Button>
            </div>
          )}
        </div>
      </div>
    </header>
  );
}
