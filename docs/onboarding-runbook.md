# Runbook de Onboarding — Toth CRM (MVP Comercial)

**Objetivo:** colocar um novo cliente em produção no Toth CRM (multi-tenant compartilhado) em **2 a 4 dias úteis**, com WhatsApp Cloud API oficial, IA BYOK, transcrição de áudio e réguas automáticas D+1 / D+3.

## Pré-requisitos do cliente (Dia 0)
1. Número de WhatsApp Business (ou número novo) no Meta Business Manager.
2. App na Meta for Developers com produto **WhatsApp Cloud API** ativo:
   - `Phone Number ID`
   - `Access Token` permanente (System User com `whatsapp_business_messaging` e `whatsapp_business_management`)
   - `App Secret`
   - `Webhook Verify Token` (gerado pela Nox)
3. Chave de API de IA (BYOK — ex.: OpenAI) com saldo ativo para chat (`gpt-4o-mini`) e transcrição (`gpt-4o-mini-transcribe`).
4. 2 Templates aprovados na Meta (categoria *Utility* ou *Marketing*, idioma `pt_BR`):
   - `followup_d1` (D+1 — 24h)
   - `followup_d3` (D+3 — 72h)
5. Base de conhecimento inicial (FAQ, serviços, horários, políticas) e tom de voz.

## Passo a passo técnico (Dias 1–2)
1. **Criar conta/empresa no Toth:**
   - Cadastrar o tenant em `/cadastro` (ou via seeder/API) com usuário administrador do cliente.
2. **Configurar WhatsApp Cloud API (criptografado em repouso):**
   - Na tela `/setup/whatsapp` (ou em `/configuracoes` → **WhatsApp (Meta Cloud API)**):
     - `whatsapp.driver` = `meta_cloud`
     - `whatsapp.meta.phone_number_id`
     - `whatsapp.meta.access_token`
     - `whatsapp.meta.app_secret`
     - `whatsapp.meta.verify_token`
   - No Meta for Developers, apontar o Webhook para:
     - Callback URL: `https://<api-toth>/api/webhooks/whatsapp`
     - Verify Token: o mesmo salvo em `whatsapp.meta.verify_token`
     - Assinar o campo `messages`.
3. **Configurar IA (BYOK) e Transcrição de Áudio:**
   - Em `/configuracoes` → **IA**:
     - `ai.base_url` = `https://api.openai.com/v1`
     - `ai.api_key` = chave BYOK do cliente (armazenada criptografada)
     - `ai.model` = `gpt-4o-mini`
     - `ai.transcription_model` = `gpt-4o-mini-transcribe`
     - `embedding.model` = `text-embedding-3-small`
     - `ai.system_prompt` = instruções do cliente (tom, regras, critérios de handoff humano).
4. **Carregar Base de Conhecimento (RAG) e Funil:**
   - Subir os documentos em `/settings/knowledge` e validar o status indexado.
   - Ajustar etapas do Kanban em `/settings/pipeline`.
5. **Configurar Réguas de Follow-up (D+1 / D+3):**
   - Em `/configuracoes` → **Follow-ups automáticos**:
     - Conferir `followup_d1` (24h) e `followup_d3` (72h), nomes dos templates aprovados na Meta e mensagens de fallback.
   - Garantir no servidor que o scheduler (`php artisan follow-ups:send-due`) está ativo no cron/worker a cada minuto.

## Validação ponta a ponta (Dia 3)
- [ ] Enviar mensagem de texto para o número do cliente → verificar resposta da IA e card no Kanban.
- [ ] Enviar áudio curto → verificar transcrição automática (`[Áudio transcrito] ...`) e resposta coerente.
- [ ] Testar handoff humano na Inbox → confirmar pausa da IA e cancelamento de follow-ups pendentes.
- [ ] Validar disparo de follow-up (ou dry-run com `delay_hours` reduzido em ambiente de teste).

## Go-live e entrega (Dia 4)
- Entregar acesso ao painel para a equipe do cliente.
- Monitorar as primeiras 24h de mensagens reais e ajustar o `system_prompt` se necessário.
