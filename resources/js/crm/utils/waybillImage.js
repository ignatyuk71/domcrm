import { canvasAsPng } from '@/crm/utils/clipboardImage';

// Обмежуємо розмір полотна до виділення пам’яті під усі сторінки.
const MAX_HEIGHT = 16384;
const MAX_PIXELS = 16000000;

export function waybillViewport(page) {
  const sheet = page.getViewport({ scale: 1 });
  return page.getViewport({ scale: Math.min(1152 / sheet.width, 1600 / sheet.height) });
}

export async function waybillAsPng(pdf, firstPageCanvas, signal) {
  signal.throwIfAborted();
  if (pdf.numPages === 1) return canvasAsPng(firstPageCanvas);

  let width = firstPageCanvas.width;
  let height = firstPageCanvas.height;
  const remaining = [];
  for (let number = 2; number <= pdf.numPages; number++) {
    const page = await pdf.getPage(number);
    signal.throwIfAborted();
    const viewport = waybillViewport(page);
    width = Math.max(width, Math.ceil(viewport.width));
    height += Math.ceil(viewport.height);
    if (height > MAX_HEIGHT || width * height > MAX_PIXELS) {
      throw new Error('ТТН завелика для одного зображення. Завантажте PDF.');
    }
    remaining.push({ page, viewport });
  }

  const image = document.createElement('canvas');
  image.width = width;
  image.height = height;
  const context = image.getContext('2d');
  if (!context) throw new Error('Браузер не зміг підготувати зображення ТТН. Завантажте PDF.');
  context.fillStyle = '#fff';
  context.fillRect(0, 0, width, height);
  context.drawImage(firstPageCanvas, 0, 0);

  let top = firstPageCanvas.height;
  const sheet = document.createElement('canvas');
  for (const { page, viewport } of remaining) {
    signal.throwIfAborted();
    sheet.width = Math.ceil(viewport.width);
    sheet.height = Math.ceil(viewport.height);
    const task = page.render({ canvas: sheet, viewport });
    const cancel = () => task.cancel();
    signal.addEventListener('abort', cancel);
    try {
      await task.promise;
    } finally {
      signal.removeEventListener('abort', cancel);
    }
    context.drawImage(sheet, 0, top);
    top += sheet.height;
  }
  signal.throwIfAborted();
  return canvasAsPng(image);
}
