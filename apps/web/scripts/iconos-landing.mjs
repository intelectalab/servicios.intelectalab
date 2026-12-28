// Fuente de íconos de la landing con solo los íconos que se usan (la completa de Google pesa 4 MB).
// Al agregar un ícono nuevo (class "ms", o la lista de LandingContent.php) hay que correrlo:
//   node scripts/iconos-landing.mjs      (desde apps/web; necesita internet)
// Material Symbols Outlined, licencia Apache 2.0.
import { readFileSync, readdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const root = join(import.meta.dirname, "..");
const icons = new Set();

// Los que se eligen en la consola para las tarjetas.
const php = readFileSync(join(root, "../api/app/Modules/Subscription/Support/LandingContent.php"), "utf8");
for (const [, name] of php.match(/const ICONS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)) icons.add(name);

// Los escritos en las pantallas.
for (const file of readdirSync(join(root, "src"), { recursive: true })) {
  if (!/\.tsx?$/.test(file)) continue;
  const code = readFileSync(join(root, "src", file), "utf8");
  for (const [, name] of code.matchAll(/class(?:Name)?="ms"[^>]*>([a-z0-9_]+)</g)) icons.add(name);
  // nosotros/page.tsx: ["hub", "Título", …]
  if (/nosotros.page\.tsx$/.test(file)) for (const [, name] of code.matchAll(/^\s*\["([a-z_]+)",/gm)) icons.add(name);
}

const names = [...icons].sort();
const css = await fetch(
  `https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,400,0,0&icon_names=${names.join(",")}`,
  { headers: { "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0.0.0 Safari/537.36" } },
);
if (!css.ok) throw new Error(`Google Fonts respondió ${css.status}: revisa que todos los nombres existan (${names.join(", ")})`);
const url = (await css.text()).match(/url\((https:[^)]+)\) format\('woff2'\)/)[1];
const font = Buffer.from(await (await fetch(url)).arrayBuffer());
writeFileSync(join(root, "public/fonts/iconos-landing.woff2"), font);
console.log(`${names.length} íconos, ${Math.round(font.length / 1024)} KB: ${names.join(" ")}`);
