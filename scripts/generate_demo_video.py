import os
import math
import numpy as np
from PIL import Image, ImageDraw, ImageFont
import imageio

OUTPUT_DIR = os.path.join(os.path.dirname(__file__), "..", "apps", "web", "public")
OUTPUT_PATH = os.path.join(OUTPUT_DIR, "demo-intelectaerp.mp4")

WIDTH = 1920
HEIGHT = 1080
FPS = 24
DURATION_PER_SCENE = 4.5  # seconds
TOTAL_SCENES = 4
TOTAL_FRAMES = int(FPS * DURATION_PER_SCENE * TOTAL_SCENES)

# Colors (IntelectaERP palette)
BG_DARK = (11, 18, 32)
SURFACE_WHITE = (255, 255, 255)
SURFACE_CARD = (248, 250, 252)
PRIMARY_BLUE = (37, 99, 235)
NAVY_HEADER = (30, 58, 138)
ACCENT_ORANGE = (242, 115, 33)
EMERALD_GREEN = (16, 185, 129)
TEXT_DARK = (15, 23, 42)
TEXT_MUTED = (100, 116, 139)
BORDER_GRAY = (226, 232, 240)
TRACK_GRAY = (51, 65, 85)

# Try loading standard Windows system fonts, fallback to default
def get_font(size, bold=False):
    font_names = [
        "C:\\Windows\\Fonts\\segoeuib.ttf" if bold else "C:\\Windows\\Fonts\\segoeui.ttf",
        "C:\\Windows\\Fonts\\arialbd.ttf" if bold else "C:\\Windows\\Fonts\\arial.ttf",
        "C:\\Windows\\Fonts\\calibrib.ttf" if bold else "C:\\Windows\\Fonts\\calibri.ttf"
    ]
    for fn in font_names:
        if os.path.exists(fn):
            try:
                return ImageFont.truetype(fn, size)
            except Exception:
                pass
    return ImageFont.load_default()

FONT_TITLE = get_font(42, bold=True)
FONT_HEADING = get_font(32, bold=True)
FONT_SUBTITLE = get_font(22, bold=False)
FONT_BODY = get_font(20, bold=False)
FONT_BODY_BOLD = get_font(20, bold=True)
FONT_SMALL = get_font(16, bold=False)
FONT_TINY = get_font(13, bold=True)

def draw_rounded_rect(draw, bbox, radius, fill, outline=None, width=1):
    draw.rounded_rectangle(bbox, radius=radius, fill=fill, outline=outline, width=width)

def render_frame(frame_idx):
    time_sec = frame_idx / FPS
    scene_idx = min(int(time_sec / DURATION_PER_SCENE), TOTAL_SCENES - 1)
    scene_progress = (time_sec % DURATION_PER_SCENE) / DURATION_PER_SCENE

    # Canvas
    img = Image.new("RGB", (WIDTH, HEIGHT), BG_DARK)
    draw = ImageDraw.Draw(img)

    # Top Brand Bar
    draw.rectangle([(0, 0), (WIDTH, 90)], fill=(15, 23, 42))
    # Logo
    draw.rounded_rectangle([(60, 20), (105, 70)], radius=8, fill=PRIMARY_BLUE)
    draw.text((70, 26), "I", font=FONT_HEADING, fill=(255, 255, 255))
    draw.text((120, 24), "Intelecta", font=FONT_TITLE, fill=(255, 255, 255))
    draw.text((285, 24), "ERP", font=FONT_TITLE, fill=ACCENT_ORANGE)
    draw.text((375, 36), "|  Flujo Operativo Completo en Vivo", font=FONT_SUBTITLE, fill=TEXT_MUTED)

    # Global Progress Scrubber Bar at top
    total_progress = frame_idx / TOTAL_FRAMES
    draw.rectangle([(0, 88), (WIDTH, 92)], fill=TRACK_GRAY)
    draw.rectangle([(0, 88), (int(WIDTH * total_progress), 92)], fill=ACCENT_ORANGE)

    # Window Container (Simulating web browser)
    win_x0, win_y0, win_x1, win_y1 = 80, 130, WIDTH - 80, HEIGHT - 120
    draw_rounded_rect(draw, [(win_x0, win_y0), (win_x1, win_y1)], radius=16, fill=SURFACE_WHITE)

    # Browser Header
    draw_rounded_rect(draw, [(win_x0, win_y0), (win_x1, win_y0 + 55)], radius=16, fill=(241, 245, 249))
    # Dots
    draw.ellipse([(win_x0 + 20, win_y0 + 20), (win_x0 + 34, win_y0 + 34)], fill=(239, 68, 68))
    draw.ellipse([(win_x0 + 42, win_y0 + 20), (win_x0 + 56, win_y0 + 34)], fill=(245, 158, 11))
    draw.ellipse([(win_x0 + 64, win_y0 + 20), (win_x0 + 78, win_y0 + 34)], fill=(16, 185, 129))

    # Browser URL bar
    urls = [
        "https://app.intelectaerp.com/operaciones/ordenes/OS-0892",
        "https://app.intelectaerp.com/campo/parte-trabajo?id=PT-1044",
        "https://app.intelectaerp.com/facturacion/comprobantes/F001-00004821",
        "https://app.intelectaerp.com/finanzas/rentabilidad-servicio"
    ]
    draw_rounded_rect(draw, [(win_x0 + 100, win_y0 + 12), (win_x0 + 780, win_y0 + 44)], radius=8, fill=(255, 255, 255), outline=BORDER_GRAY)
    draw.text((win_x0 + 120, win_y0 + 17), urls[scene_idx], font=FONT_SMALL, fill=(71, 85, 105))

    # Scene Badge Right
    scene_titles = [
        "1. ÓRDENES & ASIGNACIÓN DE TÉCNICOS",
        "2. APP DE CAMPO & FIRMA DIGITAL",
        "3. FACTURACIÓN ELECTRÓNICA & SUNAT",
        "4. RENTABILIDAD & CONCILIACIÓN BANCARIA"
    ]
    draw_rounded_rect(draw, [(win_x1 - 420, win_y0 + 12), (win_x1 - 20, win_y0 + 44)], radius=8, fill=PRIMARY_BLUE)
    draw.text((win_x1 - 400, win_y0 + 18), scene_titles[scene_idx], font=FONT_TINY, fill=(255, 255, 255))

    # SCENE CONTENTS
    content_y = win_y0 + 80

    if scene_idx == 0:
        # SCENE 1: ORDEN DE SERVICIO
        draw.text((win_x0 + 50, content_y), "Orden de Servicio #OS-0892", font=FONT_TITLE, fill=TEXT_DARK)
        draw.text((win_x0 + 50, content_y + 50), "Mantenimiento Preventivo Subestación 220kV  |  Cliente: Minera del Sur S.A.", font=FONT_SUBTITLE, fill=TEXT_MUTED)

        # Left Card: Contrato & SLA
        c1_x0, c1_y0, c1_x1, c1_y1 = win_x0 + 50, content_y + 110, win_x0 + 820, content_y + 560
        draw_rounded_rect(draw, [(c1_x0, c1_y0), (c1_x1, c1_y1)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((c1_x0 + 30, c1_y0 + 25), "DATOS DEL SERVICIO Y CONTRATO", font=FONT_HEADING, fill=NAVY_HEADER)

        rows = [
            ("Tipo de Servicio:", "Electromecánico de Alta Tensión"),
            ("Contrato Marco:", "CM-2026-04 (Vigente hasta Dic 2027)"),
            ("Bolsa de Horas:", "48 Horas Restantes"),
            ("Tarifa Convenida:", "US$ 85.00 / hora técnico"),
            ("SLA Comprometido:", "Atención máxima en 4 horas"),
            ("Prioridad:", "ALTA CRÍTICA")
        ]
        curr_y = c1_y0 + 85
        for label, val in rows:
            draw.text((c1_x0 + 30, curr_y), label, font=FONT_BODY, fill=TEXT_MUTED)
            draw.text((c1_x0 + 320, curr_y), val, font=FONT_BODY_BOLD, fill=PRIMARY_BLUE if "Bolsa" in label or "SLA" in label else TEXT_DARK)
            draw.line([(c1_x0 + 30, curr_y + 35), (c1_x1 - 30, curr_y + 35)], fill=(226, 232, 240), width=1)
            curr_y += 55

        # Right Card: Despacho del Técnico
        c2_x0, c2_y0, c2_x1, c2_y1 = win_x0 + 860, content_y + 110, win_x1 - 50, content_y + 560
        draw_rounded_rect(draw, [(c2_x0, c2_y0), (c2_x1, c2_y1)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((c2_x0 + 30, c2_y0 + 25), "ASIGNACIÓN Y DESPACHO EN TIEMPO REAL", font=FONT_HEADING, fill=NAVY_HEADER)

        # Tech Profile Box
        draw_rounded_rect(draw, [(c2_x0 + 30, c2_y0 + 80), (c2_x1 - 30, c2_y0 + 200)], radius=10, fill=(255, 255, 255), outline=PRIMARY_BLUE, width=2)
        draw.ellipse([(c2_x0 + 50, c2_y0 + 105), (c2_x0 + 120, c2_y0 + 175)], fill=PRIMARY_BLUE)
        draw.text((c2_x0 + 68, c2_y0 + 123), "CM", font=FONT_HEADING, fill=(255, 255, 255))
        draw.text((c2_x0 + 145, c2_y0 + 105), "Ing. Carlos Mendoza Rivera", font=FONT_HEADING, fill=TEXT_DARK)
        draw.text((c2_x0 + 145, c2_y0 + 145), "Especialista Residente  |  Furgón Móvil A-14  |  GPS En Ruta", font=FONT_BODY, fill=TEXT_MUTED)

        # Live dispatch status animation
        draw.text((c2_x0 + 30, c2_y0 + 240), "Estado del Despacho:", font=FONT_BODY_BOLD, fill=TEXT_DARK)
        steps = [
            ("1. Asignado", True),
            ("2. Confirmado", True),
            ("3. En Ruta", scene_progress > 0.3),
            ("4. En Faena", scene_progress > 0.8)
        ]
        step_x = c2_x0 + 30
        for name, active in steps:
            col = EMERALD_GREEN if active else (203, 213, 225)
            draw_rounded_rect(draw, [(step_x, c2_y0 + 280), (step_x + 180, c2_y0 + 330)], radius=6, fill=col)
            draw.text((step_x + 25, c2_y0 + 292), name, font=FONT_BODY_BOLD, fill=(255, 255, 255))
            step_x += 195

        # Alert banner
        draw_rounded_rect(draw, [(c2_x0 + 30, c2_y0 + 365), (c2_x1 - 30, c2_y0 + 425)], radius=8, fill=(239, 246, 255), outline=(191, 219, 254))
        draw.text((c2_x0 + 45, c2_y0 + 382), "Notificación PWA enviada instantáneamente al teléfono del técnico.", font=FONT_BODY, fill=PRIMARY_BLUE)

    elif scene_idx == 1:
        # SCENE 2: PARTE DE CAMPO OFFLINE & FIRMA
        draw.text((win_x0 + 50, content_y), "Parte de Trabajo Móvil (PWA Offline)", font=FONT_TITLE, fill=TEXT_DARK)
        draw.text((win_x0 + 50, content_y + 50), "El técnico trabaja sin cobertura de red. Checklist, materiales y firma se sincronizan al conectar.", font=FONT_SUBTITLE, fill=TEXT_MUTED)

        # Phone mockup on left
        ph_x0, ph_y0, ph_x1, ph_y1 = win_x0 + 50, content_y + 100, win_x0 + 560, content_y + 580
        draw_rounded_rect(draw, [(ph_x0, ph_y0), (ph_x1, ph_y1)], radius=24, fill=(15, 23, 42))
        # Phone screen
        draw_rounded_rect(draw, [(ph_x0 + 12, ph_y0 + 12), (ph_x1 - 12, ph_y1 - 12)], radius=16, fill=(255, 255, 255))
        # Phone top bar
        draw.rectangle([(ph_x0 + 12, ph_y0 + 12), (ph_x1 - 12, ph_y0 + 45)], fill=(241, 245, 249))
        draw.text((ph_x0 + 30, ph_y0 + 20), "OFFLINE PWA - PARTE PT-1044", font=FONT_TINY, fill=(100, 116, 139))
        draw.text((ph_x1 - 100, ph_y0 + 20), "BATERIA 98%", font=FONT_TINY, fill=EMERALD_GREEN)

        # Checklist inside phone
        checks = [
            "Aislamiento y LOTO 5 reglas",
            "Inspección termográfica",
            "Cambio de relés térmicos 40A",
            "Prueba de aislamiento 1000V"
        ]
        chk_y = ph_y0 + 65
        for chk in checks:
            draw.ellipse([(ph_x0 + 30, chk_y), (ph_x0 + 52, chk_y + 22)], fill=EMERALD_GREEN)
            draw.text((ph_x0 + 37, chk_y + 2), "v", font=FONT_SMALL, fill=(255, 255, 255))
            draw.text((ph_x0 + 65, chk_y), chk, font=FONT_SMALL, fill=TEXT_DARK)
            chk_y += 40

        # Signature Box inside phone
        sig_y0 = ph_y0 + 245
        draw_rounded_rect(draw, [(ph_x0 + 25, sig_y0), (ph_x1 - 25, sig_y0 + 140)], radius=8, fill=(248, 250, 252), outline=BORDER_GRAY)
        draw.text((ph_x0 + 35, sig_y0 + 10), "Firma del Supervisor del Cliente:", font=FONT_TINY, fill=TEXT_MUTED)

        # Animated drawing signature line
        sig_points = [
            (ph_x0 + 60, sig_y0 + 80), (ph_x0 + 100, sig_y0 + 45), (ph_x0 + 140, sig_y0 + 95),
            (ph_x0 + 200, sig_y0 + 60), (ph_x0 + 270, sig_y0 + 100), (ph_x0 + 350, sig_y0 + 55),
            (ph_x0 + 430, sig_y0 + 85)
        ]
        pts_to_draw = int(len(sig_points) * min(1.0, scene_progress * 1.5))
        if pts_to_draw >= 2:
            draw.line(sig_points[:pts_to_draw], fill=PRIMARY_BLUE, width=3)

        draw.text((ph_x0 + 35, sig_y0 + 115), "Ing. Roberto Salas - DNI 41829012  |  11:24 am", font=FONT_TINY, fill=TEXT_MUTED)

        # Phone submit button
        btn_col = EMERALD_GREEN if scene_progress > 0.7 else PRIMARY_BLUE
        draw_rounded_rect(draw, [(ph_x0 + 25, ph_y0 + 405), (ph_x1 - 25, ph_y0 + 445)], radius=8, fill=btn_col)
        draw.text((ph_x0 + 140, ph_y0 + 417), "SINCRONIZAR PARTE", font=FONT_BODY_BOLD, fill=(255, 255, 255))

        # Right side cards: Warehouse & Instant Billing
        r_x0, r_y0, r_x1 = win_x0 + 610, content_y + 100, win_x1 - 50
        # Card 1: Descargo de stock móvil
        draw_rounded_rect(draw, [(r_x0, r_y0), (r_x1, r_y0 + 220)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((r_x0 + 30, r_y0 + 25), "DESCARGO AUTOMÁTICO DE ALMACÉN MÓVIL", font=FONT_HEADING, fill=NAVY_HEADER)
        draw.text((r_x0 + 30, r_y0 + 75), "Materiales consumidos en la orden #OS-0892:", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((r_x0 + 30, r_y0 + 115), "- 2x Relés Térmicos Schneider 40A (Descontados de Furgón A-14)", font=FONT_BODY_BOLD, fill=PRIMARY_BLUE)
        draw.text((r_x0 + 30, r_y0 + 155), "- 1x Kit de Limpieza Dieléctrica CRC 500ml", font=FONT_BODY_BOLD, fill=PRIMARY_BLUE)

        # Card 2: Aprobación inmediata
        draw_rounded_rect(draw, [(r_x0, r_y0 + 250), (r_x1, r_y0 + 470)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((r_x0 + 30, r_y0 + 275), "VALIDEZ LEGAL Y CONFORMIDAD", font=FONT_HEADING, fill=NAVY_HEADER)
        draw.text((r_x0 + 30, r_y0 + 325), "El acta digital firmada incluye coordenadas GPS y fecha/hora exacta.", font=FONT_BODY, fill=TEXT_MUTED)
        draw.text((r_x0 + 30, r_y0 + 365), "Pasa automáticamente al módulo de facturación sin digitación manual.", font=FONT_BODY_BOLD, fill=EMERALD_GREEN)

    elif scene_idx == 2:
        # SCENE 3: FACTURACIÓN ELECTRÓNICA & SUNAT DETRACCIÓN
        draw.text((win_x0 + 50, content_y), "Factura Electrónica con Detracción SUNAT", font=FONT_TITLE, fill=TEXT_DARK)
        draw.text((win_x0 + 50, content_y + 50), "Generación de UBL 2.1, cálculo SPOT del 12% y validación con CDR oficial en segundos.", font=FONT_SUBTITLE, fill=TEXT_MUTED)

        # Main Invoice Box
        inv_x0, inv_y0, inv_x1, inv_y1 = win_x0 + 50, content_y + 100, win_x1 - 50, content_y + 570
        draw_rounded_rect(draw, [(inv_x0, inv_y0), (inv_x1, inv_y1)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)

        # Invoice Header
        draw.text((inv_x0 + 40, inv_y0 + 25), "FACTURA ELECTRÓNICA: F001-00004821", font=FONT_HEADING, fill=NAVY_HEADER)
        draw.text((inv_x0 + 40, inv_y0 + 70), "Emisor: GRUPO DE SOLUCIONES CREATIVAS (RUC: 20607431117)", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x0 + 40, inv_y0 + 100), "Cliente: MINERA DEL SUR S.A. (RUC: 20492817291)", font=FONT_BODY, fill=TEXT_DARK)

        # CDR Stamp Box
        draw_rounded_rect(draw, [(inv_x1 - 420, inv_y0 + 20), (inv_x1 - 40, inv_y0 + 115)], radius=10, fill=(236, 253, 245), outline=EMERALD_GREEN, width=2)
        draw.text((inv_x1 - 400, inv_y0 + 35), "SUNAT: CDR ACEPTADO", font=FONT_HEADING, fill=(5, 150, 105))
        draw.text((inv_x1 - 400, inv_y0 + 75), "Código 0: La factura ha sido aceptada", font=FONT_SMALL, fill=(6, 95, 70))

        # Items Table
        tbl_y0 = inv_y0 + 150
        draw.rectangle([(inv_x0 + 40, tbl_y0), (inv_x1 - 40, tbl_y0 + 45)], fill=(241, 245, 249))
        draw.text((inv_x0 + 60, tbl_y0 + 12), "DESCRIPCIÓN DEL SERVICIO", font=FONT_BODY_BOLD, fill=TEXT_DARK)
        draw.text((inv_x1 - 450, tbl_y0 + 12), "CANT.", font=FONT_BODY_BOLD, fill=TEXT_DARK)
        draw.text((inv_x1 - 320, tbl_y0 + 12), "P. UNIT.", font=FONT_BODY_BOLD, fill=TEXT_DARK)
        draw.text((inv_x1 - 180, tbl_y0 + 12), "TOTAL", font=FONT_BODY_BOLD, fill=TEXT_DARK)

        # Row 1
        draw.text((inv_x0 + 60, tbl_y0 + 65), "Servicio de Mantenimiento Preventivo Subestación (OS-0892)", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 440, tbl_y0 + 65), "1.00", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 330, tbl_y0 + 65), "S/ 18,400.00", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 190, tbl_y0 + 65), "S/ 18,400.00", font=FONT_BODY_BOLD, fill=TEXT_DARK)

        # Row 2
        draw.text((inv_x0 + 60, tbl_y0 + 115), "Suministro 2x Relés Schneider 40A", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 440, tbl_y0 + 115), "2.00", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 330, tbl_y0 + 115), "S/ 1,656.00", font=FONT_BODY, fill=TEXT_DARK)
        draw.text((inv_x1 - 190, tbl_y0 + 115), "S/ 3,312.00", font=FONT_BODY_BOLD, fill=TEXT_DARK)

        # Detraction Banner
        detr_y0 = tbl_y0 + 175
        draw_rounded_rect(draw, [(inv_x0 + 40, detr_y0), (inv_x1 - 40, detr_y0 + 85)], radius=8, fill=(254, 243, 199), outline=(245, 158, 11))
        draw.text((inv_x0 + 60, detr_y0 + 16), "OPERACIÓN SUJETA AL SISTEMA DE DETRACCIONES (SPOT 12%)", font=FONT_BODY_BOLD, fill=(180, 83, 9))
        draw.text((inv_x0 + 60, detr_y0 + 48), "Cód 022 (Mantenimiento de bienes)  |  Cta. Banco de la Nación: 00-068-192841  |  Monto SPOT: S/ 2,605.44", font=FONT_BODY, fill=(146, 64, 14))

        # Totals Bar
        tot_y = detr_y0 + 105
        draw.text((inv_x1 - 450, tot_y), "TOTAL COMPROBANTE:", font=FONT_HEADING, fill=TEXT_DARK)
        draw.text((inv_x1 - 190, tot_y), "S/ 21,712.00", font=FONT_TITLE, fill=PRIMARY_BLUE)

    elif scene_idx == 3:
        # SCENE 4: RENTABILIDAD & CONCILIACIÓN CONTABLE
        draw.text((win_x0 + 50, content_y), "Rentabilidad, Conciliación y Contabilidad", font=FONT_TITLE, fill=TEXT_DARK)
        draw.text((win_x0 + 50, content_y + 50), "Márgenes brutos reales calculados al céntimo y exportación directa a Concar / Siscont.", font=FONT_SUBTITLE, fill=TEXT_MUTED)

        # 3 KPI Cards
        kpi_y0 = content_y + 100
        kpi_w = 540
        # KPI 1: Margen Bruto
        draw_rounded_rect(draw, [(win_x0 + 50, kpi_y0), (win_x0 + 50 + kpi_w, kpi_y0 + 160)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((win_x0 + 80, kpi_y0 + 20), "MARGEN BRUTO REAL", font=FONT_SMALL, fill=TEXT_MUTED)
        draw.text((win_x0 + 80, kpi_y0 + 55), "41.8%", font=FONT_TITLE, fill=EMERALD_GREEN)
        draw.text((win_x0 + 80, kpi_y0 + 115), "+4.2% por encima del presupuesto", font=FONT_SMALL, fill=PRIMARY_BLUE)

        # KPI 2: Costo Total
        k2_x = win_x0 + 100 + kpi_w
        draw_rounded_rect(draw, [(k2_x, kpi_y0), (k2_x + kpi_w, kpi_y0 + 160)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((k2_x + 30, kpi_y0 + 20), "COSTO DIRECTO TOTAL", font=FONT_SMALL, fill=TEXT_MUTED)
        draw.text((k2_x + 30, kpi_y0 + 55), "S/ 12,630.00", font=FONT_TITLE, fill=TEXT_DARK)
        draw.text((k2_x + 30, kpi_y0 + 115), "Mano de Obra: S/ 7,200 | Materiales: S/ 5,430", font=FONT_SMALL, fill=TEXT_MUTED)

        # KPI 3: Cobranza Conciliada
        k3_x = k2_x + kpi_w + 50
        draw_rounded_rect(draw, [(k3_x, kpi_y0), (win_x1 - 50, kpi_y0 + 160)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((k3_x + 30, kpi_y0 + 20), "CONCILIACIÓN BANCARIA", font=FONT_SMALL, fill=TEXT_MUTED)
        draw.text((k3_x + 30, kpi_y0 + 55), "100% Conciliado", font=FONT_TITLE, fill=PRIMARY_BLUE)
        draw.text((k3_x + 30, kpi_y0 + 115), "Abono BCP #91823 + Constancia SPOT", font=FONT_SMALL, fill=EMERALD_GREEN)

        # Bank Reconcile Detail Card
        rec_y0 = kpi_y0 + 190
        draw_rounded_rect(draw, [(win_x0 + 50, rec_y0), (win_x1 - 50, rec_y0 + 260)], radius=12, fill=SURFACE_CARD, outline=BORDER_GRAY)
        draw.text((win_x0 + 80, rec_y0 + 25), "EXTRACTO BANCARIO Y ASIENTOS CUADRADOS AUTOMÁTICAMENTE", font=FONT_HEADING, fill=NAVY_HEADER)

        rec_rows = [
            ("BCP Cta Cte Soles:", "S/ 19,106.56 (Neto facturado) - Transferencia Interbancaria 891720"),
            ("Banco de la Nación SPOT:", "S/ 2,605.44 (Detracción 12%) - Constancia SUNAT #482910"),
            ("Exportación Contable:", "Asientos generados en formato compatible Concar, Siscont y SIRE SUNAT")
        ]
        r_y = rec_y0 + 80
        for l1, l2 in rec_rows:
            draw.text((win_x0 + 80, r_y), l1, font=FONT_BODY_BOLD, fill=PRIMARY_BLUE)
            draw.text((win_x0 + 400, r_y), l2, font=FONT_BODY, fill=TEXT_DARK)
            r_y += 50

    # Bottom Narration Banner (Subtitles)
    narr_y0 = win_y1 + 18
    draw_rounded_rect(draw, [(win_x0, narr_y0), (win_x1, narr_y0 + 75)], radius=10, fill=(15, 23, 42))

    narrations = [
        "1/4  |  Se genera la orden OS-0892 con contrato y SLA de 4 horas, y se despacha al técnico en campo con furgón móvil.",
        "2/4  |  El técnico completa el checklist offline, descuenta repuestos del almacén móvil y el cliente firma en el celular.",
        "3/4  |  Factura electrónica F001-00004821 emitida con detracción SPOT del 12% a cuenta del BN y validada con CDR SUNAT.",
        "4/4  |  Conciliación con extracto BCP, cálculo exacto de margen bruto (41.8%) y exportación directa a Concar y Siscont."
    ]
    draw.text((win_x0 + 30, narr_y0 + 25), narrations[scene_idx], font=FONT_BODY_BOLD, fill=(255, 255, 255))

    # Timecode
    sec_int = int(time_sec)
    timecode_str = f"{sec_int // 60:02d}:{sec_int % 60:02d} / 03:45"
    draw.text((win_x1 - 180, narr_y0 + 26), timecode_str, font=FONT_BODY, fill=TEXT_MUTED)

    return np.array(img)

def generate_video():
    print(f"Generando video demo: {TOTAL_FRAMES} frames ({TOTAL_FRAMES / FPS:.1f}s) a {FPS} FPS...")
    os.makedirs(OUTPUT_DIR, exist_ok=True)

    # Use imageio with ffmpeg
    writer = imageio.get_writer(
        OUTPUT_PATH,
        fps=FPS,
        codec="libx264",
        quality=8,
        pixelformat="yuv420p"
    )

    for i in range(TOTAL_FRAMES):
        frame = render_frame(i)
        writer.append_data(frame)
        if i % 48 == 0 or i == TOTAL_FRAMES - 1:
            print(f"Progreso: {i + 1}/{TOTAL_FRAMES} frames ({(i + 1) / TOTAL_FRAMES * 100:.1f}%)")

    writer.close()
    print(f"Video generado con éxito en: {OUTPUT_PATH}")

if __name__ == "__main__":
    generate_video()
