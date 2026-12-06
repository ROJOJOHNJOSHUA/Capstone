import test from 'node:test';
import assert from 'node:assert/strict';
import {
  adjustBrightness,
  binarize,
  createImage,
  getAutoRotation,
  hasUnevenLighting,
  isBinaryImage,
  otsuThreshold,
  processBirthCertificatePixels,
  rotateImage,
  toGrayscale,
  assessImageQuality,
  createInkSampler,
  estimateSkew,
  rotateByAngle,
  detectDocumentQuad,
  flattenBackground,
  measureSharpness,
  warpPerspective,
} from './birthCertificateImage.js';

function rgbaImage(width, height, pixel) {
  const data = new Uint8ClampedArray(width * height * 4);
  for (let index = 0; index < width * height; index += 1) {
    const [red, green, blue] = typeof pixel === 'function' ? pixel(index % width, Math.floor(index / width)) : pixel;
    data.set([red, green, blue, 255], index * 4);
  }
  return createImage(width, height, data);
}

test('converts to luminance grayscale and removes a yellowish tint', () => {
  const gray = toGrayscale(rgbaImage(2, 1, [240, 220, 150]));
  const expected = Math.round(0.299 * 240 + 0.587 * 220 + 0.114 * 150);
  assert.deepEqual([...gray.data.slice(0, 4)], [expected, expected, expected, 255]);
});

test('brightness multiplier of 1.2 raises dark values and clips at 255', () => {
  const result = adjustBrightness(rgbaImage(2, 1, (x) => (x === 0 ? [100, 100, 100] : [250, 250, 250])), 1.2, 1);
  assert.equal(result.data[0], 120);
  assert.equal(result.data[4], 255);
});

test('rotates real pixels clockwise, counter-clockwise and upside down', () => {
  // 2x1 image: left pixel red, right pixel blue.
  const image = rgbaImage(2, 1, (x) => (x === 0 ? [255, 0, 0] : [0, 0, 255]));
  const clockwise = rotateImage(image, 90);
  assert.equal(clockwise.width, 1);
  assert.equal(clockwise.height, 2);
  assert.equal(clockwise.data[0], 255);
  assert.equal(clockwise.data[4 + 2], 255);
  const counter = rotateImage(image, 270);
  assert.equal(counter.data[2], 255);
  assert.equal(counter.data[4], 255);
  const flipped = rotateImage(image, 180);
  assert.equal(flipped.data[2], 255);
  assert.equal(flipped.data[4], 255);
  assert.equal(getAutoRotation(870, 637), 270);
  assert.equal(getAutoRotation(637, 870), 0);
});

test('Otsu thresholding yields only pure black and white pixels and keeps dark text', () => {
  const image = rgbaImage(10, 10, (x) => (x < 3 ? [30, 30, 30] : [230, 230, 230]));
  assert.ok(otsuThreshold(image) >= 30 && otsuThreshold(image) < 230);
  const { image: binary, method } = binarize(image, { method: 'otsu' });
  assert.equal(method, 'otsu');
  assert.ok(isBinaryImage(binary));
  assert.equal(binary.data[0], 0);
  assert.equal(binary.data[9 * 4], 255);
});

test('adaptive thresholding keeps text on a shadowed background', () => {
  const image = rgbaImage(60, 60, (x, y) => {
    const background = 120 + x * 2;
    return x === 30 && y > 10 && y < 50 ? [background - 60, background - 60, background - 60] : [background, background, background];
  });
  assert.equal(hasUnevenLighting(image), true);
  const { image: binary, method } = binarize(image, { method: 'adaptive' });
  assert.equal(method, 'adaptive');
  assert.ok(isBinaryImage(binary));
  assert.equal(binary.data[(30 * 60 + 30) * 4], 0);
  assert.equal(binary.data[(30 * 60 + 10) * 4], 255);
});

test('full pipeline rotates a landscape upload and defaults to a gentle (non-forced binary) result', () => {
  const image = rgbaImage(200, 100, (x) => (x % 20 < 3 ? [40, 40, 20] : [235, 225, 160]));
  const { stages, metadata } = processBirthCertificatePixels(image, { rotation: null });
  assert.equal(metadata.rotation, 270);
  assert.equal(metadata.originalSize.width, 200);
  assert.equal(stages.rotated.width, 100);
  assert.equal(stages.rotated.height, 200);
  assert.ok(metadata.upscaleFactor >= 1);
  assert.ok(['A', 'B', 'C', 'D'].includes(metadata.selectedCandidate));
  assert.equal(metadata.binaryUsed, metadata.selectedCandidate === 'D');
});

test('forced variants select only their candidate pool and never mutate the source', () => {
  const make = () => rgbaImage(300, 400, (x, y) => (x % 9 < 2 && y % 7 < 4 ? [90, 90, 90] : [200, 200, 195]));
  const source = make();
  const before = source.data.slice();
  const gray = processBirthCertificatePixels(source, { rotation: 0, perspective: false, deskew: false, variant: 'grayscale' });
  assert.ok(['B', 'C'].includes(gray.metadata.selectedCandidate));
  assert.equal(gray.metadata.binaryUsed, false);
  assert.ok(gray.metadata.grayscale);
  assert.deepEqual(source.data, before);
  const corrected = processBirthCertificatePixels(make(), { rotation: 0, perspective: false, deskew: false, variant: 'corrected' });
  assert.equal(corrected.metadata.selectedCandidate, 'A');
  assert.equal(corrected.metadata.binaryUsed, false);
  const binary = processBirthCertificatePixels(make(), { rotation: 0, perspective: false, deskew: false, variant: 'binary' });
  assert.equal(binary.metadata.selectedCandidate, 'D');
  assert.ok(binary.metadata.binaryVerified);
});

test('processing keeps the cropped region at original pixel resolution (no shrink)', () => {
  const page = rgbaImage(600, 800, (x, y) => (x % 9 < 2 && y % 7 < 4 ? [60, 60, 60] : [225, 225, 220]));
  const { stages, metadata } = processBirthCertificatePixels(page, { rotation: 0, perspective: false, deskew: false, cropMode: 'full' });
  assert.ok(stages.output.width >= stages.cropped.width);
  assert.ok(stages.output.height >= stages.cropped.height);
  assert.ok(metadata.upscaleFactor <= 2);
});

// A portrait form: white margins around a printed frame with text rows.
const formPage = (x, y) => {
  const inside = x >= 60 && x < 540 && y >= 60 && y < 740;
  return inside && x % 9 < 2 && y % 7 < 4 ? [30, 30, 30] : [235, 235, 228];
};

test('preserves the full page when pixel bounds cannot prove section boundaries', () => {
  const page = rgbaImage(600, 800, formPage);
  const { metadata, stages } = processBirthCertificatePixels(page, { rotation: 0, perspective: false, deskew: false });
  assert.equal(metadata.layoutDetected, false);
  assert.equal(metadata.cropApplied, false);
  assert.equal(stages.cropped.width, 600);
  assert.equal(stages.cropped.height, 800);
  assert.ok(Math.abs(metadata.contentBounds.x - 60) < 12);
  const wide = rgbaImage(600, 300, (x, y) => (x % 9 < 2 && y % 7 < 4 ? [30, 30, 30] : [235, 235, 228]));
  const widePrep = processBirthCertificatePixels(wide, { rotation: 0, perspective: false, deskew: false });
  assert.equal(widePrep.metadata.cropApplied, false);
  const full = processBirthCertificatePixels(page, { rotation: 0, perspective: false, deskew: false, cropMode: 'full' });
  assert.equal(full.metadata.cropApplied, false);
  assert.equal(full.metadata.cropRectangle.height, 800);
});

test('preserves an already black-and-white page without thresholding or resampling', () => {
  const source = rgbaImage(400, 500, (x, y) => (x % 18 < 2 && y % 16 < 8 ? [0, 0, 0] : [255, 255, 255]));
  const result = processBirthCertificatePixels(source, { rotation: 0, perspective: false, deskew: false });
  assert.equal(result.metadata.sourceBinary, true);
  assert.equal(result.metadata.selectedCandidate, 'A');
  assert.equal(result.metadata.upscaleFactor, 1);
  assert.deepEqual(result.stages.output.data, source.data);
  assert.ok(!result.metadata.operations.includes('adaptive-threshold'));
});

test('avoids grayscale conversion when the source is already grayscale', () => {
  const source = rgbaImage(400, 500, (x, y) => (x % 18 < 2 && y % 16 < 8 ? [45, 45, 45] : [235, 235, 235]));
  const result = processBirthCertificatePixels(source, { rotation: 0, perspective: false, deskew: false });
  assert.equal(result.metadata.sourceGrayscale, true);
  assert.equal(result.metadata.sourceBinary, false);
  assert.ok(!result.metadata.operations.includes('grayscale'));
});

test('deskew levels a slightly rotated page', () => {
  const rows = (x, y) => ((y % 14 < 5 && x > 60 && x < 540) ? [30, 30, 30] : [235, 235, 228]);
  const level = rgbaImage(600, 800, rows);
  assert.equal(estimateSkew(level).reliable, false);
  const tilted = rotateByAngle(level, 3);
  const skew = estimateSkew(tilted);
  assert.ok(skew.reliable);
  const fixed = rotateByAngle(tilted, skew.angle);
  assert.ok(Math.abs(estimateSkew(fixed).angle) < 0.6 || !estimateSkew(fixed).reliable);
  assert.ok(Math.abs(Math.abs(skew.angle) - 3) < 0.8);
});

test('local checkbox sampling measures ink in the marked box only', () => {
  const sampler = createInkSampler(rgbaImage(100, 40, (x, y) => (x >= 10 && x < 22 && y >= 10 && y < 22 ? [0, 0, 0] : [255, 255, 255])));
  assert.ok(sampler({ x0: 10, x1: 22, y0: 10, y1: 22 }) > 0.9);
  assert.equal(sampler({ x0: 50, x1: 62, y0: 10, y1: 22 }), 0);
});

// Page of fine text strokes on a light background.
const textPage = (x, y) => ((x % 9 < 2 && y % 7 < 4) ? [30, 30, 30] : [225, 225, 215]);

test('detects and straightens a tilted page photographed on a dark background', () => {
  const width = 400;
  const height = 400;
  const image = rgbaImage(width, height, (x, y) => {
    const u = (x - 200) * Math.cos(0.15) + (y - 200) * Math.sin(0.15);
    const v = -(x - 200) * Math.sin(0.15) + (y - 200) * Math.cos(0.15);
    return Math.abs(u) < 130 && Math.abs(v) < 170 ? textPage(x, y) : [25, 25, 25];
  });
  const found = detectDocumentQuad(image);
  assert.ok(found, 'quad detected');
  const warped = warpPerspective(image, found.quad);
  assert.ok(warped.height > warped.width);
  assert.ok(warped.width > 200);
});

test('does not crop a flat scan that already fills the frame', () => {
  assert.equal(detectDocumentQuad(rgbaImage(300, 400, textPage)), null);
});

// A form frame with internal rules, surrounded by white margins, header text and a small footer box.
function ruledForm(options = {}) {
  const { frame = [100, 150, 700, 850], rules = [250, 350, 450, 550], omit = false } = options;
  return rgbaImage(800, 1000, (x, y) => {
    if (!omit) {
      const [left, top, right, bottom] = frame;
      const inX = x >= left && x <= right;
      const inY = y >= top && y <= bottom;
      const onFrame = (inX && (Math.abs(y - top) <= 1 || Math.abs(y - bottom) <= 1)) || (inY && (Math.abs(x - left) <= 1 || Math.abs(x - right) <= 1));
      const onRule = inX && rules.some((rule) => Math.abs(y - rule) <= 1);
      const onColumn = inY && Math.abs(x - 350) <= 1;
      if (onFrame || onRule || onColumn) return [40, 40, 40];
      // A short underline in the footer, far shorter than the frame.
      if (y >= 939 && y <= 940 && x >= 60 && x <= 300) return [40, 40, 40];
    }
    return (y < 100 || (x % 11 < 2 && y % 9 < 4 && y > 160 && y < 840 && x > 110 && x < 690)) && y % 7 < 4 && x % 9 < 3 ? [60, 60, 60] : [235, 235, 228];
  });
}

test('keeps the whole page for a ruled form because pixel rules alone cannot prove where the sections end', () => {
  const processed = processBirthCertificatePixels(ruledForm(), { rotation: 0, perspective: false, deskew: false });
  assert.equal(processed.metadata.cropApplied, false);
  assert.equal(processed.stages.cropped.width, 800);
  assert.equal(processed.stages.cropped.height, 1000);
  assert.ok(processed.stages.output.width >= 800, 'resolution of the page is not reduced');
});

test('quality check reports blur and low contrast as unreadable, and sharp text as good', () => {
  const sharp = toGrayscale(rgbaImage(500, 500, textPage));
  const good = assessImageQuality(sharp, sharp, { originalSize: { width: 500, height: 500 } });
  assert.ok(measureSharpness(sharp) > 40);
  assert.notEqual(good.status, 'unreadable');
  const faint = toGrayscale(rgbaImage(500, 500, (x, y) => ((x % 9 < 2 && y % 7 < 4) ? [200, 200, 200] : [225, 225, 225])));
  assert.ok(assessImageQuality(faint, faint, { originalSize: { width: 500, height: 500 } }).issues.some((i) => i.code === 'contrast'));
  const flat = toGrayscale(rgbaImage(500, 500, [210, 210, 210]));
  assert.equal(assessImageQuality(flat, flat, { originalSize: { width: 500, height: 500 } }).status, 'unreadable');
});

test('shadow flattening evens out lighting without erasing text strokes', () => {
  const shaded = toGrayscale(rgbaImage(300, 300, (x, y) => {
    const [r] = textPage(x, y);
    const light = 0.5 + (x / 300) * 0.5;
    const value = Math.round(r * light);
    return [value, value, value];
  }));
  const flat = flattenBackground(shaded);
  const paper = (img, x) => img.data[(150 * img.width + x) * 4];
  const gapBefore = Math.abs(paper(shaded, 8) - paper(shaded, 290));
  const gapAfter = Math.abs(paper(flat, 8) - paper(flat, 290));
  assert.ok(gapAfter < gapBefore);
  let ink = 0;
  for (let x = 100; x < 200; x += 1) if (flat.data[(2 * flat.width + x) * 4] < 120) ink += 1;
  assert.ok(ink > 5);
});
