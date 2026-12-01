export function canvasAsPng(canvas) {
  return new Promise((resolve, reject) => {
    canvas.toBlob(blob => {
      if (blob?.size) resolve(blob);
      else reject(new Error('Не вдалося створити PNG.'));
    }, 'image/png');
  });
}

export async function imageAsPng(src, signal) {
  const image = new Image();
  image.crossOrigin = 'anonymous';
  image.src = src;
  try {
    await image.decode();
  } catch {
    throw new Error('Не вдалося прочитати фото. Перевірте, чи воно доступне для копіювання.');
  }
  signal?.throwIfAborted();
  const canvas = document.createElement('canvas');
  canvas.width = image.naturalWidth;
  canvas.height = image.naturalHeight;
  const context = canvas.getContext('2d');
  if (!context) throw new Error('Не вдалося підготувати зображення.');
  context.drawImage(image, 0, 0);
  return canvasAsPng(canvas);
}

export async function copyPng(prepare) {
  if (!navigator.clipboard?.write || typeof ClipboardItem === 'undefined') {
    throw new Error('Копіювання зображень недоступне. Відкрийте CRM через HTTPS у браузері з підтримкою цієї функції.');
  }
  // Safari приймає запис під час самого кліку. PNG може бути готовий пізніше.
  const png = Promise.resolve().then(prepare);
  try {
    const item = new ClipboardItem({ 'image/png': png });
    await Promise.all([png, navigator.clipboard.write([item])]);
  } catch (error) {
    // Якщо браузер одразу відхилив запис, перетворення зображення все ще може завершитися помилкою.
    void png.catch(() => {});
    if (error instanceof DOMException) {
      throw new Error('Браузер не записав зображення. Перевірте дозвіл на буфер обміну й повторіть спробу.');
    }
    throw error;
  }
}
