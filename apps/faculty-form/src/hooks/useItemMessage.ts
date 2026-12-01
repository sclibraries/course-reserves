import { useCallback } from 'react';
import { CommunicationsAPI, type CreateMessageRequest } from '@/services/api/communications';
import { getSafeErrorFeedback, notify } from '@/services/notify';

export function useItemMessage(submissionUuid: string | undefined, afterSend?: () => void) {
  return useCallback(async (data: CreateMessageRequest) => {
    if (!submissionUuid) return;
    try {
      await new CommunicationsAPI().createMessage(submissionUuid, data);
      notify.success('Message sent to library staff');
      afterSend?.();
    } catch (error) {
      const feedback = getSafeErrorFeedback(error, "Couldn't send the message");
      notify.error(feedback.message, { reference: feedback.reference });
      throw error;
    }
  }, [afterSend, submissionUuid]);
}
