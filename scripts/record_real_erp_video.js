const { chromium } = require("c:/ARCHIVOS/Proyecto Nuevo/erp-saas/apps/web/node_modules/@playwright/test");
const path = require("path");
const fs = require("fs");
const { execSync } = require("child_process");

const VIDEOS_DIR = path.resolve(__dirname, "videos");
if (!fs.existsSync(VIDEOS_DIR)) {
  fs.mkdirSync(VIDEOS_DIR, { recursive: true });
}

// Clean old videos
fs.readdirSync(VIDEOS_DIR).forEach((f) => {
  try { fs.unlinkSync(path.join(VIDEOS_DIR, f)); } catch (e) {}
});

async function smoothScroll(page, distance, steps = 8) {
  for (let i = 0; i < steps; i++) {
    await page.mouse.wheel(0, distance / steps);
    await page.waitForTimeout(50);
  }
}

async function recordERP() {
  console.log("Iniciando grabación real del ERP con Microsoft Edge...");

  const browser = await chromium.launch({
    channel: "msedge",
    headless: true,
  });

  const context = await browser.newContext({
    viewport: { width: 1920, height: 1080 },
    recordVideo: {
      dir: VIDEOS_DIR,
      size: { width: 1920, height: 1080 },
    },
  });

  const page = await context.newPage();

  // 1. LOGIN
  console.log("Paso 1: Iniciando sesión en el ERP...");
  await page.goto("http://app.localhost:3000/login", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(800);

  await page.fill("#email", "e2e-admin@erp-saas.test");
  await page.waitForTimeout(300);
  await page.fill("#password", "E2e-aHgQEHG9TPD1-zgpVRv-qKRA");
  await page.waitForTimeout(400);
  await page.click("button[type='submit']");
  await page.waitForURL("**/dashboard", { timeout: 8000 });
  await page.waitForTimeout(1500);

  // 2. DASHBOARD
  console.log("Paso 2: Grabando Dashboard principal...");
  await smoothScroll(page, 350, 10);
  await page.waitForTimeout(1200);
  await smoothScroll(page, -350, 10);
  await page.waitForTimeout(800);

  // 3. ÓRDENES DE TRABAJO
  console.log("Paso 3: Navegando a Órdenes de Trabajo...");
  await page.goto("http://app.localhost:3000/work-orders", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(1500);
  await smoothScroll(page, 300, 8);
  await page.waitForTimeout(1200);
  await smoothScroll(page, -300, 8);
  await page.waitForTimeout(800);

  // 4. FACTURACIÓN Y COMPROBANTES (SUNAT)
  console.log("Paso 4: Navegando a Facturación y Comprobantes...");
  await page.goto("http://app.localhost:3000/invoices", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(1500);
  await smoothScroll(page, 300, 8);
  await page.waitForTimeout(1200);
  await smoothScroll(page, -300, 8);
  await page.waitForTimeout(800);

  // 5. INVENTARIO Y STOCK
  console.log("Paso 5: Navegando a Inventario y Almacenes...");
  await page.goto("http://app.localhost:3000/inventory/stock", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(1500);
  await smoothScroll(page, 250, 8);
  await page.waitForTimeout(1000);

  // 6. APP DEL TÉCNICO EN CAMPO
  console.log("Paso 6: Mostrando App del Técnico en Campo...");
  await page.goto("http://app.localhost:3000/campo", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(2000);

  // 7. CIERRE EN DASHBOARD
  console.log("Paso 7: Retorno al Dashboard...");
  await page.goto("http://app.localhost:3000/dashboard", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(1500);

  console.log("Finalizando grabación y cerrando páginas...");
  const videoObj = page.video();
  await page.close();
  await context.close();
  await browser.close();

  const rawVideoPath = await videoObj.path();
  console.log(`Video guardado en: ${rawVideoPath}`);

  const finalMp4Path = path.resolve(__dirname, "..", "apps", "web", "public", "demo-intelectaerp.mp4");
  const posterPath = path.resolve(__dirname, "..", "apps", "web", "public", "demo-poster.jpg");

  console.log("Convirtiendo a MP4 con ffmpeg vía Python...");

  const pyConvert = `
import imageio
import imageio_ffmpeg
import subprocess

raw_path = r"${rawVideoPath.replace(/\\/g, "/")}"
out_path = r"${finalMp4Path.replace(/\\/g, "/")}"
ffmpeg_bin = imageio_ffmpeg.get_ffmpeg_exe()

cmd = [
    ffmpeg_bin, "-y",
    "-i", raw_path,
    "-c:v", "libx264",
    "-preset", "fast",
    "-crf", "18",
    "-pix_fmt", "yuv420p",
    out_path
]
subprocess.run(cmd, check=True)
print("MP4 generado con éxito!")

# Extract poster from second 3
reader = imageio.get_reader(out_path)
frame = reader.get_data(min(72, reader.count_frames() - 1))
from PIL import Image
Image.fromarray(frame).save(r"${posterPath.replace(/\\/g, "/")}", quality=95)
print("Poster extraído con éxito!")
`;

  fs.writeFileSync(path.join(__dirname, "convert.py"), pyConvert, "utf8");
  execSync("python scripts/convert.py", { stdio: "inherit" });

  console.log("¡PROCESO COMPLETADO! El video real del ERP está listo.");
}

recordERP().catch(console.error);
