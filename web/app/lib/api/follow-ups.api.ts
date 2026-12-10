import { apiRequest } from "~/lib/api/client";
import type { ApiResponse } from "~/types/crm";

export type FollowUpRule = {
  id: number;
  company_id: number;
  code: string;
  name: string;
  delay_hours: number;
  template_name: string | null;
  template_language: string;
  message_content: string;
  is_active: boolean;
};

export type UpdateFollowUpRulePayload = Partial<
  Pick<
    FollowUpRule,
    | "name"
    | "delay_hours"
    | "template_name"
    | "template_language"
    | "message_content"
    | "is_active"
  >
>;

export const followUpsApi = {
  listRules() {
    return apiRequest<ApiResponse<FollowUpRule[]>>("/follow-ups/rules");
  },

  updateRule(id: number, payload: UpdateFollowUpRulePayload) {
    return apiRequest<ApiResponse<FollowUpRule>>(`/follow-ups/rules/${id}`, {
      method: "PUT",
      body: payload,
    });
  },
};
