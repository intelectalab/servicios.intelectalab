import {
  Award, CalendarDays, ChartColumn, CircleCheck, Clock, FileCheck2, GraduationCap, Headset, HeartPulse, Layers,
  Lightbulb, MapPin, Package, Receipt, ShieldCheck, Sparkles, Star, Truck, Users, Wrench, type LucideIcon,
} from "lucide-react";

/** Una tarjeta informativa del panel de la página de ingreso (hasta 3 por empresa). */
export type LoginCard = { icon: string; title: string; text: string | null };

/**
 * Íconos que puede llevar una tarjeta, con su nombre en castellano para el selector.
 * La API acepta solo estas claves (Branding::LOGIN_CARD_ICONS): si se añade una, va en los dos lados.
 */
export const LOGIN_CARD_ICONS: { key: string; label: string; icon: LucideIcon }[] = [
  { key: "layers", label: "Capas / fases", icon: Layers },
  { key: "file-check", label: "Documento revisado", icon: FileCheck2 },
  { key: "award", label: "Constancia / premio", icon: Award },
  { key: "shield", label: "Seguridad", icon: ShieldCheck },
  { key: "clock", label: "Reloj / horario", icon: Clock },
  { key: "calendar", label: "Calendario", icon: CalendarDays },
  { key: "users", label: "Equipo / personas", icon: Users },
  { key: "wrench", label: "Herramienta / servicio", icon: Wrench },
  { key: "truck", label: "Envío / reparto", icon: Truck },
  { key: "receipt", label: "Comprobante / pago", icon: Receipt },
  { key: "chart", label: "Gráfico / reportes", icon: ChartColumn },
  { key: "headset", label: "Soporte / atención", icon: Headset },
  { key: "check", label: "Visto bueno", icon: CircleCheck },
  { key: "star", label: "Estrella / calidad", icon: Star },
  { key: "map-pin", label: "Ubicación", icon: MapPin },
  { key: "lightbulb", label: "Idea / consejo", icon: Lightbulb },
  { key: "graduation", label: "Educación", icon: GraduationCap },
  { key: "heart", label: "Salud", icon: HeartPulse },
  { key: "package", label: "Paquete / producto", icon: Package },
  { key: "sparkles", label: "Novedad", icon: Sparkles },
];

export const loginCardIcon = (key: string): LucideIcon => LOGIN_CARD_ICONS.find((i) => i.key === key)?.icon ?? Sparkles;
