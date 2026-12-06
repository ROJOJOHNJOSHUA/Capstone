from __future__ import annotations

import cv2
import numpy as np

_CROP_LEFT = 0.42
_CROP_RIGHT = 0.87
_CROP_TOP = 0.10
_CROP_BOTTOM = 0.69


def preprocess_birth_certificate_image(image: np.ndarray) -> np.ndarray:
    if image.ndim not in (2, 3):
        raise ValueError("Birth certificate image must be grayscale or RGB.")

    height, width = image.shape[:2]
    x0 = int(width * _CROP_LEFT)
    x1 = int(width * _CROP_RIGHT)
    y0 = int(height * _CROP_TOP)
    y1 = int(height * _CROP_BOTTOM)
    cropped = image[y0:y1, x0:x1]
    if cropped.size == 0:
        raise ValueError("Birth certificate crop is empty.")

    if cropped.ndim == 3:
        if cropped.shape[2] == 3:
            grayscale = cv2.cvtColor(cropped, cv2.COLOR_RGB2GRAY)
        elif cropped.shape[2] == 4:
            grayscale = cv2.cvtColor(cropped, cv2.COLOR_RGBA2GRAY)
        else:
            raise ValueError("Birth certificate image has an unsupported color format.")
    else:
        grayscale = cropped.copy()

    sigma = max(3.0, min(grayscale.shape) * 0.02)
    background = cv2.GaussianBlur(grayscale, (0, 0), sigmaX=sigma, sigmaY=sigma)
    corrected = cv2.divide(grayscale, np.maximum(background, 1), scale=255)
    return cv2.createCLAHE(
        clipLimit=2.0,
        tileGridSize=(8, 8),
    ).apply(corrected)
