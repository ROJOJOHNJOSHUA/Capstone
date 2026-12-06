from __future__ import annotations

import unittest

import cv2
import numpy as np

from app.preprocessing import preprocess_birth_certificate_image


class BirthCertificatePreprocessingTests(unittest.TestCase):
    def test_crops_reference_region_as_grayscale_at_multiple_resolutions(self) -> None:
        for scale in (1, 2):
            height, width = 635 * scale, 870 * scale
            image = np.full((height, width, 3), (216, 226, 190), dtype=np.uint8)
            x = int(width * 0.55)
            y = int(height * 0.35)
            cv2.putText(
                image,
                "CHILD",
                (x, y),
                cv2.FONT_HERSHEY_SIMPLEX,
                1.2 * scale,
                (25, 25, 25),
                3 * scale,
            )

            processed = preprocess_birth_certificate_image(image)

            self.assertEqual(processed.ndim, 2)
            self.assertEqual(
                processed.shape,
                (
                    int(height * 0.69) - int(height * 0.10),
                    int(width * 0.87) - int(width * 0.42),
                ),
            )
            self.assertLess(int(processed.min()), int(processed.max()))

    def test_ignores_pixels_outside_reference_crop(self) -> None:
        image = np.full((635, 870, 3), (216, 226, 190), dtype=np.uint8)
        cv2.rectangle(image, (10, 10), (80, 60), (0, 0, 0), -1)

        processed = preprocess_birth_certificate_image(image)

        self.assertEqual(int(processed.min()), int(processed.max()))


if __name__ == "__main__":
    unittest.main()
