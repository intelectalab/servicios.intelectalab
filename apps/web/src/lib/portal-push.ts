/**
 * Avisos al celular del portal (Web Push, HU-POR-PWA). El navegador crea la suscripción con la clave
 * pública VAPID de la plataforma y la API la guarda para esa persona; el service worker (public/sw.js)
 * muestra el aviso y abre la página del portal al tocarlo.
 */
import { apiFetch } from "@/lib/api";

export type PushState = "unsupported" | "unavailable" | "denied" | "off" | "on";

export const pushSupported = () =>
  typeof window !== "undefined" && "serviceWorker" in navigator && "PushManager" in window && "Notification" in window;

async function registration() {
  return (await navigator.serviceWorker.getRegistration("/")) ?? navigator.serviceWorker.register("/sw.js", { scope: "/", updateViaCache: "none" });
}

function keyBytes(base64url: string): Uint8Array<ArrayBuffer> {
  const padded = (base64url + "=".repeat((4 - (base64url.length % 4)) % 4)).replace(/-/g, "+").replace(/_/g, "/");
  const raw = atob(padded);
  const out = new Uint8Array(new ArrayBuffer(raw.length));
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
  return out;
}

/** Estado de los avisos en este celular para la cuenta con sesión. */
export async function pushState(): Promise<PushState> {
  if (!pushSupported()) return "unsupported";
  const sub = await (await registration()).pushManager.getSubscription();
  const query = sub ? `?endpoint=${encodeURIComponent(sub.endpoint)}` : "";
  const info = await apiFetch<{ public_key: string | null; subscribed: boolean }>(`/v1/portal/push${query}`);
  if (!info.public_key) return "unavailable";
  if (Notification.permission === "denied") return "denied";
  return sub && info.subscribed ? "on" : "off";
}

export async function enablePush(): Promise<PushState> {
  const info = await apiFetch<{ public_key: string | null }>("/v1/portal/push");
  if (!info.public_key) return "unavailable";
  const permission = await Notification.requestPermission();
  if (permission !== "granted") return permission === "denied" ? "denied" : "off";
  const reg = await registration();
  let sub = await reg.pushManager.getSubscription();
  // Una suscripción hecha con otra clave (otro entorno) no sirve: se rehace.
  if (sub && sub.options.applicationServerKey) {
    const current = new Uint8Array(sub.options.applicationServerKey);
    const wanted = keyBytes(info.public_key);
    if (current.length !== wanted.length || current.some((b, i) => b !== wanted[i])) {
      await sub.unsubscribe();
      sub = null;
    }
  }
  sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(info.public_key) });
  const json = sub.toJSON();
  await apiFetch("/v1/portal/push", { method: "POST", body: JSON.stringify({ endpoint: json.endpoint, keys: json.keys }) });
  return "on";
}

/** Desactiva en este celular. Al salir de la cuenta también se llama, para que no lleguen avisos de otra persona. */
export async function disablePush(): Promise<PushState> {
  if (!pushSupported()) return "unsupported";
  const sub = await (await registration()).pushManager.getSubscription();
  if (sub) {
    await apiFetch("/v1/portal/push", { method: "DELETE", body: JSON.stringify({ endpoint: sub.endpoint }) }).catch(() => undefined);
    await sub.unsubscribe().catch(() => undefined);
  }
  return "off";
}
