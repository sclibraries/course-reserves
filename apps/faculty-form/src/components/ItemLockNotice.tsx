import { MessageSquare } from 'lucide-react';
import { Button } from '@/components/ui/button';
import ItemMessageDialog from '@/components/Communications/ItemMessageDialog';
import type { CreateMessageRequest } from '@/services/api/communications';
import type { CourseItem } from '@/store/courseReservesStore';

interface ItemLockNoticeProps {
  item: CourseItem;
  onSubmit: (data: CreateMessageRequest) => Promise<void>;
}

function getItemMessageResourceId(item: CourseItem): number | undefined {
  if (item.backendKind !== 'new' || !item.backendItemId) return undefined;
  const id = Number(item.backendItemId);
  return Number.isSafeInteger(id) ? id : undefined;
}

export function ItemLockNotice({ item, onSubmit }: ItemLockNoticeProps) {
  if (!item.lock?.locked) return null;
  const resourceId = getItemMessageResourceId(item);

  return (
    <section aria-label={`Locked item: ${item.title}`} className="flex min-w-0 flex-col gap-3 rounded-md border border-amber-300 bg-amber-50 p-4 text-amber-950 sm:flex-row sm:items-center sm:justify-between">
      <div className="min-w-0">
        <p className="break-words font-medium">{item.title}</p>
        <p id={item.id} className="break-words text-sm">
          {item.lock.reason || 'Library staff have restricted this item.'}
        </p>
      </div>
      <ItemMessageDialog
        itemTitle={item.title}
        itemId={item.id}
        resourceId={resourceId}
        onSubmit={onSubmit}
        trigger={(
          <Button className="h-auto min-h-9 max-w-full min-w-0 whitespace-normal text-left [overflow-wrap:anywhere]" variant="outline" size="sm">
            <MessageSquare aria-hidden="true" className="mr-2 h-4 w-4 shrink-0" />
            <span>Send a message about {item.title}</span>
          </Button>
        )}
      />
    </section>
  );
}
