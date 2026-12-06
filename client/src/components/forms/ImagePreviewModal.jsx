import { useEffect, useRef, useState } from 'react';

export default function ImagePreviewModal({ isOpen, src, alt = 'Image preview', title = 'Image Preview', type = 'image/*', onClose }) {
  const canvasRef = useRef(null);
  const [zoom, setZoom] = useState(1);
  const [pdfDocument, setPdfDocument] = useState(null);
  const [pageNumber, setPageNumber] = useState(1);
  const [pdfError, setPdfError] = useState('');
  const isPdf = type === 'application/pdf';

  useEffect(() => {
    if (!isOpen) return undefined;

    const handleKeyDown = (event) => {
      if (event.key === 'Escape') onClose?.();
    };
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', handleKeyDown);

    return () => {
      document.body.style.overflow = previousOverflow;
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [isOpen, onClose]);

  useEffect(() => {
    setZoom(1);
    setPageNumber(1);
    setPdfDocument(null);
    setPdfError('');
    if (!isOpen || !src || !isPdf) return undefined;

    let active = true;
    let loadingTask;
    Promise.all([
      import('pdfjs-dist'),
      import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
    ])
      .then(([pdfjsLib, workerUrl]) => {
        if (!active) return null;
        pdfjsLib.GlobalWorkerOptions.workerSrc = workerUrl.default;
        loadingTask = pdfjsLib.getDocument(src);
        return loadingTask.promise;
      })
      .then((document) => {
        if (!document) return;
        if (active) setPdfDocument(document);
      })
      .catch((error) => {
        if (active) setPdfError(error.message || 'Could not load this PDF preview.');
      });

    return () => {
      active = false;
      loadingTask?.destroy();
    };
  }, [isOpen, isPdf, src]);

  useEffect(() => {
    if (!pdfDocument || !canvasRef.current) return undefined;
    let active = true;
    let renderTask;
    pdfDocument.getPage(pageNumber)
      .then((page) => {
        if (!active || !canvasRef.current) return;
        const baseViewport = page.getViewport({ scale: 1 });
        const containerWidth = canvasRef.current.parentElement?.clientWidth || 900;
        const fitScale = Math.min(1.5, (containerWidth - 32) / baseViewport.width);
        const viewport = page.getViewport({ scale: Math.max(0.5, fitScale * zoom) });
        const canvas = canvasRef.current;
        const context = canvas.getContext('2d');
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        renderTask = page.render({ canvasContext: context, viewport });
        return renderTask.promise;
      })
      .catch((error) => {
        if (active && error.name !== 'RenderingCancelledException') {
          setPdfError(error.message || 'Could not render this PDF page.');
        }
      });

    return () => {
      active = false;
      renderTask?.cancel();
    };
  }, [pdfDocument, pageNumber, zoom]);

  if (!isOpen || !src) return null;

  return (
    <div
      className="fixed inset-0 z-[200] flex min-h-[100dvh] items-center justify-center bg-black/75 p-3 sm:p-6"
      role="dialog"
      aria-modal="true"
      aria-label={title}
      onClick={onClose}
    >
      <div
        className="relative flex max-h-[calc(100dvh-1.5rem)] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl sm:max-h-[calc(100dvh-3rem)]"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="flex shrink-0 items-center justify-between gap-3 border-b border-slate-200 px-4 py-3 sm:px-5">
          <h2 className="min-w-0 truncate text-sm font-semibold text-[#0f2337] sm:text-base">{title}</h2>
          <button
            type="button"
            onClick={onClose}
            className="inline-flex min-h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-slate-200 px-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-[#0f2337]"
            title="Close preview"
          >
            <span aria-hidden="true">×</span>
            Close
          </button>
        </div>
        <div className="flex shrink-0 flex-wrap items-center justify-center gap-2 border-b border-slate-200 bg-white px-3 py-2">
          <button
            type="button"
            onClick={() => setZoom((current) => Math.max(0.5, current - 0.25))}
            disabled={zoom <= 0.5}
            className="min-h-9 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 disabled:opacity-40"
            aria-label="Zoom out"
          >
            Zoom −
          </button>
          <span className="min-w-12 text-center text-xs font-medium text-slate-600">{Math.round(zoom * 100)}%</span>
          <button
            type="button"
            onClick={() => setZoom((current) => Math.min(3, current + 0.25))}
            disabled={zoom >= 3}
            className="min-h-9 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 disabled:opacity-40"
            aria-label="Zoom in"
          >
            Zoom +
          </button>
          {isPdf && pdfDocument && (
            <div className="ml-1 inline-flex items-center gap-2 border-l border-slate-200 pl-3">
              <button
                type="button"
                onClick={() => setPageNumber((current) => Math.max(1, current - 1))}
                disabled={pageNumber <= 1}
                className="min-h-9 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 disabled:opacity-40"
              >
                Previous
              </button>
              <span className="text-xs font-medium text-slate-600">
                Page {pageNumber} of {pdfDocument.numPages}
              </span>
              <button
                type="button"
                onClick={() => setPageNumber((current) => Math.min(pdfDocument.numPages, current + 1))}
                disabled={pageNumber >= pdfDocument.numPages}
                className="min-h-9 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 disabled:opacity-40"
              >
                Next
              </button>
            </div>
          )}
        </div>
        <div className="flex min-h-0 flex-1 items-center justify-center overflow-auto bg-slate-100 p-3 sm:p-6">
          {isPdf ? (
            pdfError ? (
              <p className="text-sm text-rose-700" role="alert">{pdfError}</p>
            ) : pdfDocument ? (
              <canvas ref={canvasRef} aria-label={`PDF page ${pageNumber}: ${alt}`} className="max-w-none rounded-lg bg-white shadow-sm" />
            ) : (
              <p className="text-sm text-slate-600" role="status">Loading PDF preview...</p>
            )
          ) : (
            <img
              src={src}
              alt={alt}
              className="block h-auto max-h-[calc(100dvh-12rem)] max-w-full origin-center object-contain transition-transform"
              style={{ transform: `scale(${zoom})` }}
            />
          )}
        </div>
      </div>
    </div>
  );
}
