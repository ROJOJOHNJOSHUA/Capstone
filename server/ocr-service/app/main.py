from __future__ import annotations

import io
import threading
from typing import Any

import fitz
import numpy as np
from fastapi import FastAPI, File, HTTPException, UploadFile
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel

from app.parser import OCRWord, group_ocr_words, parse_psa_birth_certificate
from app.preprocessing import preprocess_birth_certificate_image

MAX_FILE_SIZE = 5 * 1024 * 1024
MAX_PDF_PAGES = 10
MAX_IMAGE_PIXELS = 24_000_000
ALLOWED_IMAGE_TYPES = {
    ".jpg": "image/jpeg",
    ".jpeg": "image/jpeg",
    ".png": "image/png",
}

app = FastAPI(
    title="Local Parish Birth Certificate OCR",
    docs_url=None,
    redoc_url=None,
    openapi_url=None,
)
_engine: Any | None = None
_engine_lock = threading.Lock()
_inference_lock = threading.Lock()


class OCRResponse(BaseModel):
    fields: dict[str, str | None]


def get_engine() -> Any:
    global _engine
    if _engine is None:
        with _engine_lock:
            if _engine is None:
                from paddleocr import PaddleOCR

                _engine = PaddleOCR(
                    use_gpu=False,
                    use_angle_cls=True,
                    lang="en",
                    show_log=False,
                )
    return _engine


def _decode_upload(filename: str, content_type: str, data: bytes) -> list[Image.Image]:
    extension = filename.lower().rsplit(".", 1)[-1] if "." in filename else ""
    extension = f".{extension}"

    if data.startswith(b"%PDF-"):
        if content_type not in {"application/pdf", "application/octet-stream"} or extension != ".pdf":
            raise HTTPException(422, "The PDF extension and content type must match.")
        try:
            pdf = fitz.open(stream=data, filetype="pdf")
        except Exception as error:
            raise HTTPException(422, "The uploaded PDF could not be opened.") from error
        if pdf.page_count < 1:
            raise HTTPException(422, "The PDF contains no pages.")
        if pdf.page_count > MAX_PDF_PAGES:
            raise HTTPException(422, f"PDF birth certificates may contain at most {MAX_PDF_PAGES} pages.")

        pages: list[Image.Image] = []
        try:
            for page in pdf:
                if page.rect.width * page.rect.height * 4 > MAX_IMAGE_PIXELS:
                    raise HTTPException(413, "A rendered PDF page exceeds the image processing limit.")
                pixmap = page.get_pixmap(matrix=fitz.Matrix(2, 2), alpha=False)
                pages.append(Image.open(io.BytesIO(pixmap.tobytes("png"))).convert("RGB"))
        finally:
            pdf.close()
        return pages

    expected_type = ALLOWED_IMAGE_TYPES.get(extension)
    if expected_type is None or content_type != expected_type:
        raise HTTPException(422, "Only matching JPG, PNG, and PDF birth certificates are supported.")

    try:
        image = Image.open(io.BytesIO(data))
        image.verify()
        image = Image.open(io.BytesIO(data)).convert("RGB")
    except (UnidentifiedImageError, OSError) as error:
        raise HTTPException(422, "The uploaded image is invalid or unreadable.") from error
    if image.width * image.height > MAX_IMAGE_PIXELS:
        raise HTTPException(413, "The uploaded image exceeds the processing dimensions limit.")
    return [image]


def _recognized_words(result: Any) -> list[OCRWord]:
    words: list[OCRWord] = []
    for page_result in result or []:
        for entry in page_result or []:
            if not isinstance(entry, (list, tuple)) or len(entry) < 2:
                continue
            box, recognition = entry[0], entry[1]
            if not isinstance(recognition, (list, tuple)) or len(recognition) < 2:
                continue
            text, confidence = recognition[0], recognition[1]
            try:
                points = [(float(point[0]), float(point[1])) for point in box]
                score = float(confidence)
            except (TypeError, ValueError, IndexError):
                continue
            if not points or not isinstance(text, str) or not text.strip() or score < 0.15:
                continue
            words.append(
                OCRWord(
                    text=text.strip(),
                    confidence=score,
                    x0=min(point[0] for point in points),
                    y0=min(point[1] for point in points),
                    x1=max(point[0] for point in points),
                    y1=max(point[1] for point in points),
                )
            )
    return words


@app.on_event("startup")
def load_ocr_model() -> None:
    get_engine()


@app.get("/health")
def health() -> dict[str, str | bool]:
    return {
        "status": "ok",
        "provider": "paddleocr",
        "device": "cpu",
        "model_loaded": _engine is not None,
    }


@app.post("/ocr/birth-certificate", response_model=OCRResponse)
async def extract_birth_certificate(document: UploadFile = File(...)) -> OCRResponse:
    if not document.filename:
        raise HTTPException(422, "Choose a birth certificate to extract.")
    data = await document.read(MAX_FILE_SIZE + 1)
    if not data:
        raise HTTPException(422, "The uploaded birth certificate is empty.")
    if len(data) > MAX_FILE_SIZE:
        raise HTTPException(413, "Birth certificates must be no larger than 5 MB.")

    try:
        pages = _decode_upload(document.filename, document.content_type or "", data)
        engine = get_engine()
        merged_fields: dict[str, str | None] = parse_psa_birth_certificate([])
        for page in pages:
            preprocessed = preprocess_birth_certificate_image(np.asarray(page))
            with _inference_lock:
                result = engine.ocr(preprocessed, cls=True)
            page_fields = parse_psa_birth_certificate(
                group_ocr_words(_recognized_words(result))
            )
            for field, value in page_fields.items():
                if value and not merged_fields.get(field):
                    merged_fields[field] = value
    except HTTPException:
        raise
    except Exception as error:
        raise HTTPException(503, "Local PaddleOCR could not process this certificate.") from error
    finally:
        await document.close()

    return OCRResponse(fields=merged_fields)
