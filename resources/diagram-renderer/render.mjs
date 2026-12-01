// Rasteriza a PNG un SVG ya armado por FlowDiagramSvgRenderer (colores/insignias/carriles ya
// dibujados — este script NUNCA decide estilo, solo toma la foto).
//
// Uso: node render.mjs <ruta-svg-entrada> <ruta-png-salida>
// Invocado desde PHP con proc_open() — NUNCA con Illuminate\Support\Facades\Process, que hace
// tronar a Node en este servidor Windows con "Assertion failed: ncrypto::CSPRNG" (ver
// AiProcedureGenerationService::runDiagramRenderer() para el mismo problema ya documentado).

import puppeteer from "puppeteer";
import path from "path";
import { pathToFileURL } from "url";

const [, , inputSvgPath, outputPngPath, scaleArg] = process.argv;
const scale = scaleArg ? parseFloat(scaleArg) : 1;

if (!inputSvgPath || !outputPngPath || !Number.isFinite(scale) || scale <= 0) {
  console.error("Uso: node render.mjs <entrada.svg> <salida.png> [factor-de-escala]");
  process.exit(1);
}

(async () => {
  // Límites propios además del de PHP: si Chrome se cuelga, el script falla en segundos en vez
  // de quedarse esperando (el 1-dic-2026 uno se quedó 2 h 23 min hasta un "socket hang up").
  const browser = await puppeteer.launch({ headless: "shell", timeout: 15000, protocolTimeout: 15000 });

  try {
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    const fileUrl = pathToFileURL(path.resolve(inputSvgPath)).href;
    await page.goto(fileUrl, { waitUntil: "load", timeout: 15000 });

    const svgHandle = await page.$("svg");
    if (!svgHandle) {
      throw new Error("El archivo de entrada no tiene un elemento <svg> en la raíz.");
    }

    const box = await svgHandle.boundingBox();
    if (!box || box.width <= 0 || box.height <= 0) {
      throw new Error("No se pudo medir el tamaño del SVG.");
    }

    // deviceScaleFactor: el SVG es vectorial (su viewBox no cambia con esto), pero la captura de
    // pantalla SÍ es un raster — sin subir este factor, el PNG final sale a 1 pixel físico por
    // punto CSS y se ve borroso/pixelado en cuanto Word lo encoge o alguien hace zoom.
    await page.setViewport({
      width: Math.ceil(box.width),
      height: Math.ceil(box.height),
      deviceScaleFactor: scale,
    });

    await svgHandle.screenshot({ path: outputPngPath, omitBackground: false });
  } finally {
    await browser.close();
  }
})().catch((err) => {
  console.error(err?.message ?? String(err));
  process.exit(1);
});
