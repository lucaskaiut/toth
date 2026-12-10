import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect, useMemo, useState } from "react";
import { Alert } from "~/components/ui/Alert";
import { Button } from "~/components/ui/Button";
import { FormField } from "~/components/ui/FormField";
import { Input } from "~/components/ui/Input";
import { Spinner } from "~/components/ui/Spinner";
import { companyConfigsApi, type CompanyConfigType } from "~/lib/api/company-configs.api";
import { followUpsApi, type FollowUpRule } from "~/lib/api/follow-ups.api";
import { COMPANY_CONFIGS_QUERY_KEY } from "~/lib/crm/constants";
import type { CompanyConfig } from "~/types/crm";

type ConfigRow = {
  key: string;
  type: CompanyConfigType;
  value: string;
};

const typeOptions: CompanyConfigType[] = ["string", "int", "bool", "json"];

function normalizeRows(configs: CompanyConfig[]): ConfigRow[] {
  return configs
    .map((cfg) => ({
      key: cfg.key,
      type: (cfg.type as CompanyConfigType) ?? "string",
      value: cfg.value ?? "",
    }))
    .sort((a, b) => a.key.localeCompare(b.key));
}

function upsertRow(rows: ConfigRow[], key: string, patch: Partial<ConfigRow>): ConfigRow[] {
  const index = rows.findIndex((r) => r.key === key);
  if (index < 0) {
    const nextRow: ConfigRow = {
      key,
      type: patch.type ?? "string",
      value: patch.value ?? "",
    };
    return [...rows, nextRow].sort((a, b) => a.key.localeCompare(b.key));
  }
  const next = [...rows];
  next[index] = { ...next[index], ...patch };
  return next;
}

function serializeValue(type: CompanyConfigType, raw: string): unknown {
  if (raw === "") return null;

  switch (type) {
    case "int": {
      const n = Number(raw);
      return Number.isFinite(n) ? Math.trunc(n) : raw;
    }
    case "bool": {
      const v = raw.trim().toLowerCase();
      if (["1", "true", "yes", "sim", "on"].includes(v)) return true;
      if (["0", "false", "no", "não", "nao", "off"].includes(v)) return false;
      return raw;
    }
    case "json": {
      try {
        return JSON.parse(raw);
      } catch {
        return raw;
      }
    }
    default:
      return raw;
  }
}

export function CompanySettingsPage() {
  const queryClient = useQueryClient();
  const [rows, setRows] = useState<ConfigRow[]>([]);
  const [newKey, setNewKey] = useState("");
  const [newType, setNewType] = useState<CompanyConfigType>("string");
  const [newValue, setNewValue] = useState("");
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const query = useQuery({
    queryKey: COMPANY_CONFIGS_QUERY_KEY,
    queryFn: () => companyConfigsApi.list(),
  });

  useEffect(() => {
    if (!query.data?.data) return;
    setRows(normalizeRows(query.data.data));
  }, [query.data?.data]);

  const aiBaseUrl = useMemo(() => rows.find((r) => r.key === "ai.base_url")?.value ?? "", [rows]);
  const aiApiKey = useMemo(() => rows.find((r) => r.key === "ai.api_key")?.value ?? "", [rows]);
  const aiModel = useMemo(() => rows.find((r) => r.key === "ai.model")?.value ?? "", [rows]);
  const aiTranscriptionModel = useMemo(
    () => rows.find((r) => r.key === "ai.transcription_model")?.value ?? "gpt-4o-mini-transcribe",
    [rows],
  );
  const embeddingModel = useMemo(
    () => rows.find((r) => r.key === "embedding.model")?.value ?? "",
    [rows],
  );
  const aiSystemPrompt = useMemo(
    () => rows.find((r) => r.key === "ai.system_prompt")?.value ?? "",
    [rows],
  );

  const whatsappDriver = useMemo(
    () => rows.find((r) => r.key === "whatsapp.driver")?.value ?? "meta_cloud",
    [rows],
  );
  const metaPhoneNumberId = useMemo(
    () => rows.find((r) => r.key === "whatsapp.meta.phone_number_id")?.value ?? "",
    [rows],
  );
  const metaAccessToken = useMemo(
    () => rows.find((r) => r.key === "whatsapp.meta.access_token")?.value ?? "",
    [rows],
  );
  const metaAppSecret = useMemo(
    () => rows.find((r) => r.key === "whatsapp.meta.app_secret")?.value ?? "",
    [rows],
  );
  const metaVerifyToken = useMemo(
    () => rows.find((r) => r.key === "whatsapp.meta.verify_token")?.value ?? "",
    [rows],
  );

  const followUpRulesQuery = useQuery({
    queryKey: ["follow-ups", "rules"],
    queryFn: () => followUpsApi.listRules(),
  });
  const [ruleDrafts, setRuleDrafts] = useState<Record<number, FollowUpRule>>({});

  useEffect(() => {
    if (!followUpRulesQuery.data?.data) return;
    const next: Record<number, FollowUpRule> = {};
    for (const rule of followUpRulesQuery.data.data) {
      next[rule.id] = rule;
    }
    setRuleDrafts(next);
  }, [followUpRulesQuery.data?.data]);

  const updateRuleMutation = useMutation({
    mutationFn: (rule: FollowUpRule) =>
      followUpsApi.updateRule(rule.id, {
        name: rule.name,
        delay_hours: rule.delay_hours,
        template_name: rule.template_name,
        template_language: rule.template_language,
        message_content: rule.message_content,
        is_active: rule.is_active,
      }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["follow-ups", "rules"] });
      setSuccessMessage("Régua de follow-up atualizada.");
      setErrorMessage(null);
      window.setTimeout(() => setSuccessMessage(null), 2500);
    },
    onError: (error) => {
      setSuccessMessage(null);
      setErrorMessage(
        error instanceof Error ? error.message : "Não foi possível atualizar a régua de follow-up.",
      );
    },
  });

  const integrationEnabled = useMemo(
    () => rows.find((r) => r.key === "integration.enabled")?.value === "true",
    [rows],
  );
  const integrationProvider = useMemo(
    () => rows.find((r) => r.key === "integration.provider")?.value ?? "nox",
    [rows],
  );
  const integrationApiToken = useMemo(
    () => rows.find((r) => r.key === "integration.api_token")?.value ?? "",
    [rows],
  );

  const saveMutation = useMutation({
    mutationFn: async () => {
      const payload = {
        configs: rows
          .filter((r) => r.key.trim() !== "")
          .map((r) => ({
            key: r.key.trim(),
            type: r.type,
            value: serializeValue(r.type, r.value),
          })),
      };

      return await companyConfigsApi.update(payload);
    },
    onSuccess: (response) => {
      queryClient.setQueryData(COMPANY_CONFIGS_QUERY_KEY, response);
      setRows(normalizeRows(response.data));
      setSuccessMessage("Configurações salvas com sucesso.");
      setErrorMessage(null);
      window.setTimeout(() => setSuccessMessage(null), 2500);
    },
    onError: (error) => {
      setSuccessMessage(null);
      setErrorMessage(error instanceof Error ? error.message : "Não foi possível salvar as configurações.");
    },
  });

  if (query.isLoading) {
    return (
      <div className="flex flex-1 items-center justify-center">
        <Spinner />
      </div>
    );
  }

  return (
    <div className="flex min-h-0 flex-1 flex-col">
      <header className="ui-page-header">
        <h1 className="text-xl font-semibold">Configurações</h1>
        <p className="text-sm text-muted">
          Configure integrações e parâmetros da sua empresa.
        </p>
      </header>

      <div className="min-h-0 flex-1 overflow-y-auto p-6">
        <div className="mx-auto flex w-full max-w-3xl flex-col gap-6">
          {successMessage ? <Alert variant="success">{successMessage}</Alert> : null}
          {errorMessage ? <Alert variant="error">{errorMessage}</Alert> : null}

          <section className="ui-panel p-5">
            <div className="mb-4">
              <h2 className="text-base font-semibold">IA</h2>
              <p className="text-sm text-muted">
                Configurações usadas para respostas automáticas.
              </p>
            </div>

            <div className="flex flex-col gap-4">
              <FormField
                id="ai.base_url"
                label="URL da API"
                hint="Endpoint OpenAI-compatible da empresa. Ex.: https://api.openai.com/v1"
              >
                <Input
                  id="ai.base_url"
                  value={aiBaseUrl}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "ai.base_url", {
                        key: "ai.base_url",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="ai.api_key"
                label="API Key"
                hint="Chave da IA (OpenAI-compatible)."
              >
                <Input
                  id="ai.api_key"
                  type="password"
                  value={aiApiKey}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "ai.api_key", {
                        key: "ai.api_key",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField id="ai.model" label="Modelo de chat" hint="Ex.: gpt-4o-mini, qwen3:4b">
                <Input
                  id="ai.model"
                  value={aiModel}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "ai.model", {
                        key: "ai.model",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="ai.transcription_model"
                label="Modelo de transcrição de áudio"
                hint="Usado na transcrição automática de áudios (BYOK). Padrão: gpt-4o-mini-transcribe"
              >
                <Input
                  id="ai.transcription_model"
                  value={aiTranscriptionModel}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "ai.transcription_model", {
                        key: "ai.transcription_model",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="embedding.model"
                label="Modelo de embedding"
                hint="Usa a mesma URL e API key da IA. Ex.: nomic-embed-text"
              >
                <Input
                  id="embedding.model"
                  value={embeddingModel}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "embedding.model", {
                        key: "embedding.model",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="ai.system_prompt"
                label="System prompt"
                hint="Instruções gerais para a IA (tom, regras, objetivos)."
              >
                <textarea
                  id="ai.system_prompt"
                  className="ui-textarea min-h-32 resize-y"
                  value={aiSystemPrompt}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "ai.system_prompt", {
                        key: "ai.system_prompt",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>
            </div>
          </section>

          <section className="ui-panel p-5">
            <div className="mb-4">
              <h2 className="text-base font-semibold">WhatsApp (Meta Cloud API)</h2>
              <p className="text-sm text-muted">
                Credenciais oficiais por empresa (criptografadas em repouso).
              </p>
            </div>

            <div className="flex flex-col gap-4">
              <FormField id="whatsapp.driver" label="Provedor">
                <select
                  id="whatsapp.driver"
                  value={whatsappDriver}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "whatsapp.driver", {
                        key: "whatsapp.driver",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                  className="ui-field px-2"
                >
                  <option value="meta_cloud">Meta WhatsApp Cloud API (oficial)</option>
                  <option value="evolution">Evolution API</option>
                </select>
              </FormField>

              <FormField
                id="whatsapp.meta.phone_number_id"
                label="Phone Number ID"
                hint="Identificador do número na Meta Cloud API."
              >
                <Input
                  id="whatsapp.meta.phone_number_id"
                  value={metaPhoneNumberId}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "whatsapp.meta.phone_number_id", {
                        key: "whatsapp.meta.phone_number_id",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="whatsapp.meta.access_token"
                label="Access Token"
                hint="Token permanente da Meta Cloud API (mascarado após salvar)."
              >
                <Input
                  id="whatsapp.meta.access_token"
                  type="password"
                  value={metaAccessToken}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "whatsapp.meta.access_token", {
                        key: "whatsapp.meta.access_token",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="whatsapp.meta.app_secret"
                label="App Secret"
                hint="Validação de assinatura HMAC-SHA256 do webhook."
              >
                <Input
                  id="whatsapp.meta.app_secret"
                  type="password"
                  value={metaAppSecret}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "whatsapp.meta.app_secret", {
                        key: "whatsapp.meta.app_secret",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>

              <FormField
                id="whatsapp.meta.verify_token"
                label="Webhook Verify Token"
                hint="Token do handshake GET /api/webhooks/whatsapp."
              >
                <Input
                  id="whatsapp.meta.verify_token"
                  type="password"
                  value={metaVerifyToken}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "whatsapp.meta.verify_token", {
                        key: "whatsapp.meta.verify_token",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>
            </div>
          </section>

          <section className="ui-panel p-5">
            <div className="mb-4">
              <h2 className="text-base font-semibold">Follow-ups automáticos (D+1 / D+3)</h2>
              <p className="text-sm text-muted">
                Enviados automaticamente após silêncio do lead (cancelados se o lead responder ou houver atendimento humano).
              </p>
            </div>

            {followUpRulesQuery.isLoading ? (
              <p className="text-sm text-muted">Carregando réguas...</p>
            ) : (
              <div className="flex flex-col gap-4">
                {Object.values(ruleDrafts).map((rule) => (
                  <div
                    key={rule.id}
                    className="flex flex-col gap-3 rounded-lg border border-black/10 p-4"
                  >
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-sm font-semibold">{rule.name} ({rule.code})</span>
                      <label className="flex items-center gap-2 text-sm">
                        <input
                          type="checkbox"
                          checked={rule.is_active}
                          onChange={(e) =>
                            setRuleDrafts((prev) => ({
                              ...prev,
                              [rule.id]: { ...rule, is_active: e.target.checked },
                            }))
                          }
                        />
                        Ativa
                      </label>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                      <FormField id={`fu-delay-${rule.id}`} label="Atraso (horas)">
                        <Input
                          id={`fu-delay-${rule.id}`}
                          type="number"
                          min={1}
                          max={720}
                          value={String(rule.delay_hours)}
                          onChange={(e) =>
                            setRuleDrafts((prev) => ({
                              ...prev,
                              [rule.id]: {
                                ...rule,
                                delay_hours: Number(e.target.value) || 24,
                              },
                            }))
                          }
                        />
                      </FormField>

                      <FormField
                        id={`fu-tpl-${rule.id}`}
                        label="Template Meta"
                        hint="Usado fora da janela de 24h"
                      >
                        <Input
                          id={`fu-tpl-${rule.id}`}
                          value={rule.template_name ?? ""}
                          onChange={(e) =>
                            setRuleDrafts((prev) => ({
                              ...prev,
                              [rule.id]: {
                                ...rule,
                                template_name: e.target.value || null,
                              },
                            }))
                          }
                        />
                      </FormField>

                      <FormField id={`fu-lang-${rule.id}`} label="Idioma">
                        <Input
                          id={`fu-lang-${rule.id}`}
                          value={rule.template_language}
                          onChange={(e) =>
                            setRuleDrafts((prev) => ({
                              ...prev,
                              [rule.id]: { ...rule, template_language: e.target.value },
                            }))
                          }
                        />
                      </FormField>
                    </div>

                    <FormField id={`fu-msg-${rule.id}`} label="Mensagem de fallback">
                      <Input
                        id={`fu-msg-${rule.id}`}
                        value={rule.message_content}
                        onChange={(e) =>
                          setRuleDrafts((prev) => ({
                            ...prev,
                            [rule.id]: { ...rule, message_content: e.target.value },
                          }))
                        }
                      />
                    </FormField>

                    <div className="flex justify-end">
                      <Button
                        type="button"
                        variant="secondary"
                        isLoading={updateRuleMutation.isPending}
                        onClick={() => updateRuleMutation.mutate(rule)}
                      >
                        Salvar régua
                      </Button>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>

          <section className="ui-panel p-5">
            <div className="mb-4">
              <h2 className="text-base font-semibold">Integração externa</h2>
              <p className="text-sm text-muted">
                Conecte sistemas como o Nox para que a IA execute ações de negócio durante o atendimento.
              </p>
            </div>

            <div className="flex flex-col gap-4">
              <FormField
                id="integration.enabled"
                label="Habilitar integração"
                hint="Quando ativo, a IA poderá usar ferramentas do sistema externo."
              >
                <label className="flex items-center gap-2 text-sm">
                  <input
                    id="integration.enabled"
                    type="checkbox"
                    checked={integrationEnabled}
                    onChange={(e) =>
                      setRows((current) =>
                        upsertRow(current, "integration.enabled", {
                          key: "integration.enabled",
                          type: "bool",
                          value: e.target.checked ? "true" : "false",
                        }),
                      )
                    }
                  />
                  Integração habilitada
                </label>
              </FormField>

              <FormField
                id="integration.provider"
                label="Sistema"
                hint="Provedor de ferramentas externas."
              >
                <select
                  id="integration.provider"
                  value={integrationProvider}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "integration.provider", {
                        key: "integration.provider",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                  className="ui-field px-2"
                >
                  <option value="nox">Nox Scheduler</option>
                </select>
              </FormField>

              <FormField
                id="integration.api_token"
                label="Token de API"
                hint="Token de autenticação do Nox. A empresa é resolvida automaticamente a partir do token."
              >
                <Input
                  id="integration.api_token"
                  type="password"
                  value={integrationApiToken}
                  onChange={(e) =>
                    setRows((current) =>
                      upsertRow(current, "integration.api_token", {
                        key: "integration.api_token",
                        type: "string",
                        value: e.target.value,
                      }),
                    )
                  }
                />
              </FormField>
            </div>
          </section>

          <section className="ui-panel p-5">
            <div className="mb-4 flex items-start justify-between gap-4">
              <div>
                <h2 className="text-base font-semibold">Avançado</h2>
                <p className="text-sm text-muted">
                  Edite chaves livres. Use com cuidado.
                </p>
              </div>
              <Button
                type="button"
                variant="secondary"
                onClick={() => {
                  setRows((current) => [...current, { key: "", type: "string", value: "" }]);
                }}
              >
                Adicionar
              </Button>
            </div>

            <div className="flex flex-col gap-3">
              {rows.length === 0 ? (
                <p className="text-sm text-muted">Nenhuma configuração cadastrada.</p>
              ) : (
                rows.map((row, index) => (
                  <div
                    key={`${row.key}:${index}`}
                    className="grid grid-cols-12 gap-2"
                  >
                    <div className="col-span-5">
                      <Input
                        value={row.key}
                        onChange={(e) =>
                          setRows((current) => {
                            const next = [...current];
                            next[index] = { ...next[index], key: e.target.value };
                            return next;
                          })
                        }
                        placeholder="chave.exemplo"
                      />
                    </div>

                    <div className="col-span-2">
                      <select
                        value={row.type}
                        onChange={(e) =>
                          setRows((current) => {
                            const next = [...current];
                            next[index] = {
                              ...next[index],
                              type: e.target.value as CompanyConfigType,
                            };
                            return next;
                          })
                        }
                        className="ui-field px-2"
                      >
                        {typeOptions.map((t) => (
                          <option key={t} value={t}>
                            {t}
                          </option>
                        ))}
                      </select>
                    </div>

                    <div className="col-span-4">
                      <Input
                        value={row.value}
                        onChange={(e) =>
                          setRows((current) => {
                            const next = [...current];
                            next[index] = { ...next[index], value: e.target.value };
                            return next;
                          })
                        }
                        placeholder="valor"
                      />
                    </div>

                    <div className="col-span-1 flex justify-end">
                      <button
                        type="button"
                        className="h-10 rounded-lg px-2 text-sm text-muted hover:bg-surface-elevated hover:text-foreground"
                        title="Remover"
                        onClick={() =>
                          setRows((current) => current.filter((_, i) => i !== index))
                        }
                      >
                        ×
                      </button>
                    </div>
                  </div>
                ))
              )}

              <div className="mt-3 grid grid-cols-12 gap-2 pt-3 shadow-[inset_0_1px_0_rgba(11,18,32,0.06)]">
                <div className="col-span-5">
                  <Input
                    value={newKey}
                    onChange={(e) => setNewKey(e.target.value)}
                    placeholder="nova.chave"
                  />
                </div>
                <div className="col-span-2">
                  <select
                    value={newType}
                    onChange={(e) => setNewType(e.target.value as CompanyConfigType)}
                    className="ui-field px-2"
                  >
                    {typeOptions.map((t) => (
                      <option key={t} value={t}>
                        {t}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="col-span-4">
                  <Input
                    value={newValue}
                    onChange={(e) => setNewValue(e.target.value)}
                    placeholder="valor"
                  />
                </div>
                <div className="col-span-1 flex justify-end">
                  <button
                    type="button"
                    className="h-10 rounded-lg px-2 text-sm text-muted hover:bg-surface-elevated hover:text-foreground"
                    title="Adicionar"
                    onClick={() => {
                      if (!newKey.trim()) return;
                      setRows((current) => [
                        ...current,
                        { key: newKey.trim(), type: newType, value: newValue },
                      ]);
                      setNewKey("");
                      setNewType("string");
                      setNewValue("");
                    }}
                  >
                    +
                  </button>
                </div>
              </div>
            </div>
          </section>

          <div className="flex items-center justify-end gap-2">
            <Button
              type="button"
              variant="secondary"
              onClick={() => void query.refetch()}
              disabled={saveMutation.isPending}
            >
              Recarregar
            </Button>
            <Button
              type="button"
              onClick={() => {
                setSuccessMessage(null);
                setErrorMessage(null);
                saveMutation.mutate();
              }}
              isLoading={saveMutation.isPending}
            >
              Salvar
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}

