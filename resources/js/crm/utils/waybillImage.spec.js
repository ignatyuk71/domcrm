import { afterEach, describe, expect, it, vi } from 'vitest';
import { canvasAsPng } from './clipboardImage';
import { waybillAsPng } from './waybillImage';

vi.mock('./clipboardImage', () => ({ canvasAsPng: vi.fn() }));
afterEach(() => {
  vi.restoreAllMocks();
  vi.clearAllMocks();
});

function firstPage() {
  const canvas = document.createElement('canvas');
  canvas.width = 1152;
  canvas.height = 576;
  return canvas;
}

describe('Зображення ТТН для буфера обміну', () => {
  it('використовує вже готову сторінку односторінкової ТТН', async () => {
    const first = firstPage();
    const pdf = { numPages: 1, getPage: vi.fn() };
    await waybillAsPng(pdf, first, new AbortController().signal);
    expect(pdf.getPage).not.toHaveBeenCalled();
    expect(canvasAsPng).toHaveBeenCalledWith(first);
  });

  it('збирає горизонтальну і вертикальну сторінки на білому тлі в початковому порядку', async () => {
    const first = firstPage();
    const context = { drawImage: vi.fn(), fillRect: vi.fn() };
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
    const page = {
      getViewport: ({ scale }) => ({ width: 400 * scale, height: 800 * scale }),
      render: vi.fn(() => ({ promise: Promise.resolve() })),
    };
    const pdf = { numPages: 2, getPage: vi.fn().mockResolvedValue(page) };
    await waybillAsPng(pdf, first, new AbortController().signal);
    expect(pdf.getPage.mock.calls).toEqual([[2]]);
    const { canvas, viewport } = page.render.mock.calls[0][0];
    expect(viewport).toEqual({ width: 800, height: 1600 });
    expect(context.fillStyle).toBe('#fff');
    expect(context.fillRect).toHaveBeenCalledWith(0, 0, 1152, 2176);
    expect(context.drawImage.mock.calls).toEqual([[first, 0, 0], [canvas, 0, 576]]);
    const image = canvasAsPng.mock.calls[0][0];
    expect([image.width, image.height]).toEqual([1152, 2176]);
  });

  it('пропонує оригінал PDF, коли повний документ перевищує розмір полотна', async () => {
    const page = {
      getViewport: ({ scale }) => ({ width: 1152 * scale, height: 1600 * scale }),
      render: vi.fn(),
    };
    const pdf = { numPages: 100, getPage: vi.fn().mockResolvedValue(page) };
    await expect(waybillAsPng(pdf, firstPage(), new AbortController().signal)).rejects.toThrow('Завантажте PDF');
    expect(page.render).not.toHaveBeenCalled();
    expect(canvasAsPng).not.toHaveBeenCalled();
  });
});
