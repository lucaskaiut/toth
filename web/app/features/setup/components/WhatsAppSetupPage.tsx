import { useMutation, useQuery } from "@tanstack/react-query";
import { useEffect, useState } from "react";
import { useNavigate } from "react-router";
import { Alert } from "~/components/ui/Alert";
import { Button } from "~/components/ui/Button";
import { FormField } from "~/components/ui/FormField";
import { Input } from "~/components/ui/Input";
import { companyConfigsApi } from "~/lib/api/company-configs.api";
import { whatsappSetupApi } from "~/lib/api/whatsapp-setup.api";
import { useAuthStore } from "~/stores/auth.store";
import type { AuthCompany } from "~/types/auth";

const POLL_INTERVAL_MS = 5000;

export function WhatsAppSetupPage() {
  const navigate = useNavigate();
  const user = useAuthStore((state) => state.user);
  const setUser = useAuthStore((state) => state.setUser);

  const [phoneNumberId, setPhoneNumberId] = useState("");
  const [accessToken, setAccessToken] = useState("");
  const [appSecret, setAppSecret] = useState("");
  const [verifyToken, setVerifyToken] = useState("");
  const [saveError, setSaveError] = useState<string | null>(null);

  const connectQuery = useQuery({
    queryKey: ["whatsapp", "connect"],
    queryFn: () => whatsappSetupApi.connect(),
  });

  const statusQuery = useQuery({
    queryKey: ["whatsapp", "connection-state"],
    queryFn: () => whatsappSetupApi.connectionState(),
    refetchInterval: POLL_INTERVAL_MS,
    enabled: connectQuery.isSuccess,
  });

  const saveMetaMutation = useMutation({
    mutationFn: async () => {
      await companyConfigsApi.update({
        configs: [
          { key: "whatsapp.driver", type: "string", value: "meta_cloud" },
          {
            key: "whatsapp.meta.phone_number_id",
            type: "string",
            value: phoneNumberId.trim(),
          },
          {
            key: "whatsapp.meta.access_token",
            type: "string",
            value: accessToken.trim(),
          },
          {
            key: "whatsapp.meta.app_secret",
            type: "string",
            value: appSecret.trim(),
          },
          {
            key: "whatsapp.meta.verify_token",
            type: "string",
            value: verifyToken.trim(),
          },
        ],
      });
      await connectQuery.refetch();
      await statusQuery.refetch();
    },
    onError: (err) => {
      setSaveError(
        err instanceof Error
          ? err.message
          : "Não foi possível salvar as credenciais da Meta Cloud API.",
      );
    },
    onSuccess: () => {
      setSaveError(null);
    },
  });

  useEffect(() => {
    if (!statusQuery.data?.data.connected) {
      return;
    }

    if (user) {
      const company: AuthCompany = {
        ...(user.company ?? {
          id: user.company_id,
          name: "",
          whatsapp: null,
        }),
        status: "active",
      };

      setUser({ ...user, company });
    }

    navigate("/kanban", { replace: true });
  }, [navigate, setUser, statusQuery.data?.data.connected, user]);

  const connectData = connectQuery.data?.data;
  const isMetaCloud = connectData?.provider === "meta_cloud";
  const qrBase64 = connectData?.base64;
  const pairingCode = connectData?.pairing_code;
  const state = statusQuery.data?.data.state;
  const isConnected = statusQuery.data?.data.connected;

  const errorMessage =
    saveError ??
    (connectQuery.error instanceof Error
      ? connectQuery.error.message
      : statusQuery.error instanceof Error
        ? statusQuery.error.message
        : null);

  return (
    <div className="ui-panel flex flex-col gap-6 p-6">
      <div className="flex flex-col gap-2">
        <h1 className="text-xl font-semibold text-foreground">
          Conectar WhatsApp
        </h1>
        <p className="text-sm text-muted">
          {isMetaCloud
            ? "Informe as credenciais oficiais da Meta WhatsApp Cloud API para ativar o CRM."
            : "Sua instância já foi criada. Escaneie o QR Code no aplicativo WhatsApp para concluir a ativação do CRM."}
        </p>
        {connectData?.instance_name ? (
          <p className="text-xs text-muted">
            {isMetaCloud ? "Phone Number ID: " : "Instância: "}
            <span className="font-mono">{connectData.instance_name}</span>
          </p>
        ) : null}
      </div>

      {errorMessage ? <Alert>{errorMessage}</Alert> : null}

      {isMetaCloud ? (
        <div className="flex flex-col gap-4">
          <FormField
            id="meta.phone_number_id"
            label="Phone Number ID"
            hint="ID do número no Meta for Developers (WhatsApp → API Setup)."
          >
            <Input
              id="meta.phone_number_id"
              value={phoneNumberId}
              onChange={(e) => setPhoneNumberId(e.target.value)}
              placeholder="Ex.: 123456789012345"
            />
          </FormField>

          <FormField
            id="meta.access_token"
            label="Access Token (permanente)"
            hint="Armazenado criptografado em repouso."
          >
            <Input
              id="meta.access_token"
              type="password"
              value={accessToken}
              onChange={(e) => setAccessToken(e.target.value)}
              placeholder="EAAG..."
            />
          </FormField>

          <FormField
            id="meta.app_secret"
            label="App Secret"
            hint="Usado para validar a assinatura X-Hub-Signature-256 do webhook."
          >
            <Input
              id="meta.app_secret"
              type="password"
              value={appSecret}
              onChange={(e) => setAppSecret(e.target.value)}
            />
          </FormField>

          <FormField
            id="meta.verify_token"
            label="Webhook Verify Token"
            hint="Token configurado no handshake GET /api/webhooks/whatsapp."
          >
            <Input
              id="meta.verify_token"
              type="password"
              value={verifyToken}
              onChange={(e) => setVerifyToken(e.target.value)}
            />
          </FormField>

          <Button
            type="button"
            onClick={() => saveMetaMutation.mutate()}
            isLoading={saveMetaMutation.isPending}
            disabled={!phoneNumberId.trim() || !accessToken.trim()}
          >
            Salvar e ativar WhatsApp
          </Button>
        </div>
      ) : (
        <>
          {connectQuery.isPending ? (
            <p className="text-sm text-muted">Gerando QR Code...</p>
          ) : null}

          {qrBase64 ? (
            <div className="flex justify-center">
              <img
                src={
                  qrBase64.startsWith("data:")
                    ? qrBase64
                    : `data:image/png;base64,${qrBase64}`
                }
                alt="QR Code WhatsApp"
                className="h-64 w-64 rounded-lg bg-white p-2 shadow-md"
              />
            </div>
          ) : null}

          {pairingCode ? (
            <p className="text-center text-sm text-foreground">
              Código de pareamento:{" "}
              <span className="font-mono font-semibold">{pairingCode}</span>
            </p>
          ) : null}

          <Button
            type="button"
            variant="secondary"
            onClick={() => connectQuery.refetch()}
            isLoading={connectQuery.isFetching}
          >
            Atualizar QR Code
          </Button>
        </>
      )}

      <div className="flex flex-col gap-2 rounded-lg bg-surface px-4 py-3 text-sm">
        <p className="font-medium text-foreground">Status da conexão</p>
        <p className="text-muted">
          {isConnected
            ? "Conectado. Redirecionando..."
            : state
              ? `Estado: ${state}`
              : isMetaCloud
                ? "Aguardando credenciais da Meta Cloud API..."
                : "Aguardando leitura do QR Code..."}
        </p>
      </div>
    </div>
  );
}
