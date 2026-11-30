import { Link } from 'react-router-dom';
import { MessageSquare } from 'lucide-react';
import { Button } from '@/components/ui/button';
import ItemMessageDialog from '@/components/Communications/ItemMessageDialog';
import { useSubmissionEditorContext } from '@/pages/SubmissionEditor/SubmissionEditorContext';
import { getItemMessageResourceId } from '@/utils/submittedEditCapabilities';
import type { CourseItem } from '@/store/courseReservesStore';

export function ItemLockNotice({ item }: { item: CourseItem }) {
  const { id, isReadOnly, sendItemMessage } = useSubmissionEditorContext();
  if (item.lock?.kind == null) return null;

  return (
    <div className="mt-2 min-w-0 space-y-1">
      <p id={`${item.id}-lock-reason`} className="break-words text-xs text-muted-foreground">
        {item.lock.reason}
      </p>
      {isReadOnly ? (
        <Link className="inline-block min-h-9 py-2 text-sm text-primary underline underline-offset-4" to={`/submission/${id}`}>
          Send a message from the request page
        </Link>
      ) : (
        <ItemMessageDialog
          itemTitle={item.title}
          itemId={item.id}
          resourceId={getItemMessageResourceId(item)}
          onSubmit={sendItemMessage}
          trigger={(
            <Button className="h-auto min-h-9 max-w-full min-w-0 whitespace-normal px-0 text-left [overflow-wrap:anywhere]" variant="link" size="sm">
              <MessageSquare aria-hidden="true" className="mr-2 h-4 w-4 shrink-0" />
              <span>Send a message about {item.title}</span>
            </Button>
          )}
        />
      )}
    </div>
  );
}
