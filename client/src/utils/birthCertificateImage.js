// Pure pixel operations on { data: Uint8ClampedArray (RGBA), width, height } objects.
// They run on real pixel data so the processed bytes are what gets encoded and sent to OCR.

export const DEFAULT_BRIGHTNESS = 1.2;
export const DEFAULT_CONTRAST = 1.08;

// Upright-frame region that holds CHILD, MOTHER and FATHER, with padding so no field is clipped.
export const PSA_UPRIGHT_CROP = { left: 0.08, top: 0.1, right: 0.71, bottom: 0.605 };

export function createImage(width, height, data = new Uint8ClampedArray(width * height * 4)) {
  return { width, height, data };
}

export function getAutoRotation(width, height) {
  // Sideways PSA scans are most commonly turned counter-clockwise; the user can override this.
  return width > height ? 270 : 0;
}

export function normalizeRotation(degrees) {
  const normalized = ((Math.round(Number(degrees) / 90) * 90) % 360 + 360) % 360;
  return normalized;
}

export function rotateImage(image, degrees) {
  const rotation = normalizeRotation(degrees);
  if (rotation === 0) return image;
  const { width, height, data } = image;
  const swap = rotation === 90 || rotation === 270;
  const outWidth = swap ? height : width;
  const outHeight = swap ? width : height;
  const out = new Uint8ClampedArray(outWidth * outHeight * 4);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      let nx;
      let ny;
      if (rotation === 90) {
        nx = height - 1 - y;
        ny = x;
      } else if (rotation === 180) {
        nx = width - 1 - x;
        ny = height - 1 - y;
      } else {
        nx = y;
        ny = width - 1 - x;
      }
      const source = (y * width + x) * 4;
      const target = (ny * outWidth + nx) * 4;
      out[target] = data[source];
      out[target + 1] = data[source + 1];
      out[target + 2] = data[source + 2];
      out[target + 3] = data[source + 3];
    }
  }
  return createImage(outWidth, outHeight, out);
}

export function getCropRectangle(width, height, crop = PSA_UPRIGHT_CROP) {
  const left = Math.max(0, Math.floor(width * crop.left));
  const top = Math.max(0, Math.floor(height * crop.top));
  const right = Math.min(width, Math.ceil(width * crop.right));
  const bottom = Math.min(height, Math.ceil(height * crop.bottom));
  return { x: left, y: top, width: Math.max(1, right - left), height: Math.max(1, bottom - top) };
}

export function cropImage(image, rectangle) {
  const out = new Uint8ClampedArray(rectangle.width * rectangle.height * 4);
  for (let row = 0; row < rectangle.height; row += 1) {
    const start = ((rectangle.y + row) * image.width + rectangle.x) * 4;
    out.set(image.data.subarray(start, start + rectangle.width * 4), row * rectangle.width * 4);
  }
  return createImage(rectangle.width, rectangle.height, out);
}

export function toGrayscale(image) {
  const out = new Uint8ClampedArray(image.data.length);
  for (let index = 0; index < image.data.length; index += 4) {
    const alpha = image.data[index + 3] / 255;
    // Transparent pixels are composited onto white before the luminance is computed.
    const red = image.data[index] * alpha + 255 * (1 - alpha);
    const green = image.data[index + 1] * alpha + 255 * (1 - alpha);
    const blue = image.data[index + 2] * alpha + 255 * (1 - alpha);
    const gray = Math.round(0.299 * red + 0.587 * green + 0.114 * blue);
    out[index] = gray;
    out[index + 1] = gray;
    out[index + 2] = gray;
    out[index + 3] = 255;
  }
  return createImage(image.width, image.height, out);
}

export function adjustBrightness(image, multiplier = DEFAULT_BRIGHTNESS, contrast = DEFAULT_CONTRAST) {
  const out = new Uint8ClampedArray(image.data.length);
  for (let index = 0; index < image.data.length; index += 4) {
    const brightened = Math.min(255, image.data[index] * multiplier);
    const value = Math.round(Math.min(255, Math.max(0, (brightened - 128) * contrast + 128)));
    out[index] = value;
    out[index + 1] = value;
    out[index + 2] = value;
    out[index + 3] = 255;
  }
  return createImage(image.width, image.height, out);
}

export function otsuThreshold(image) {
  const histogram = new Array(256).fill(0);
  for (let index = 0; index < image.data.length; index += 4) histogram[image.data[index]] += 1;
  const total = image.width * image.height;
  let sum = 0;
  for (let level = 0; level < 256; level += 1) sum += level * histogram[level];
  let backgroundWeight = 0;
  let backgroundSum = 0;
  let best = 128;
  let bestVariance = -1;
  for (let level = 0; level < 256; level += 1) {
    backgroundWeight += histogram[level];
    if (!backgroundWeight) continue;
    const foregroundWeight = total - backgroundWeight;
    if (!foregroundWeight) break;
    backgroundSum += level * histogram[level];
    const backgroundMean = backgroundSum / backgroundWeight;
    const foregroundMean = (sum - backgroundSum) / foregroundWeight;
    const variance = backgroundWeight * foregroundWeight * (backgroundMean - foregroundMean) ** 2;
    if (variance > bestVariance) {
      bestVariance = variance;
      best = level;
    }
  }
  return best;
}

// A large spread of coarse block averages indicates shadows or uneven lighting.
export function hasUnevenLighting(image, blocks = 6, spreadLimit = 18) {
  const means = [];
  for (let by = 0; by < blocks; by += 1) {
    for (let bx = 0; bx < blocks; bx += 1) {
      const x0 = Math.floor((bx * image.width) / blocks);
      const x1 = Math.floor(((bx + 1) * image.width) / blocks);
      const y0 = Math.floor((by * image.height) / blocks);
      const y1 = Math.floor(((by + 1) * image.height) / blocks);
      let sum = 0;
      let count = 0;
      const stepX = Math.max(1, Math.floor((x1 - x0) / 20));
      const stepY = Math.max(1, Math.floor((y1 - y0) / 20));
      for (let y = y0; y < y1; y += stepY) {
        for (let x = x0; x < x1; x += stepX) {
          sum += image.data[(y * image.width + x) * 4];
          count += 1;
        }
      }
      if (count) means.push(sum / count);
    }
  }
  if (!means.length) return false;
  const average = means.reduce((total, value) => total + value, 0) / means.length;
  const deviation = Math.sqrt(means.reduce((total, value) => total + (value - average) ** 2, 0) / means.length);
  return deviation > spreadLimit;
}

function adaptiveBinary(image, windowSize, offset) {
  const { width, height, data } = image;
  const stride = width + 1;
  const integral = new Float64Array(stride * (height + 1));
  for (let y = 0; y < height; y += 1) {
    let rowSum = 0;
    for (let x = 0; x < width; x += 1) {
      rowSum += data[(y * width + x) * 4];
      integral[(y + 1) * stride + x + 1] = integral[y * stride + x + 1] + rowSum;
    }
  }
  const half = Math.max(1, Math.floor(windowSize / 2));
  const out = new Uint8ClampedArray(data.length);
  for (let y = 0; y < height; y += 1) {
    const y0 = Math.max(0, y - half);
    const y1 = Math.min(height, y + half + 1);
    for (let x = 0; x < width; x += 1) {
      const x0 = Math.max(0, x - half);
      const x1 = Math.min(width, x + half + 1);
      const area = (x1 - x0) * (y1 - y0);
      const sum = integral[y1 * stride + x1] - integral[y0 * stride + x1]
        - integral[y1 * stride + x0] + integral[y0 * stride + x0];
      const value = data[(y * width + x) * 4] < sum / area - offset ? 0 : 255;
      const target = (y * width + x) * 4;
      out[target] = value;
      out[target + 1] = value;
      out[target + 2] = value;
      out[target + 3] = 255;
    }
  }
  return createImage(width, height, out);
}

export function binarize(image, { method = 'auto', threshold = null, offset = 10 } = {}) {
  const resolved = method === 'auto' ? (hasUnevenLighting(image) ? 'adaptive' : 'otsu') : method;
  if (resolved === 'adaptive') {
    const windowSize = Math.max(15, Math.round(Math.min(image.width, image.height) / 12) | 1);
    return { image: adaptiveBinary(image, windowSize, offset), method: 'adaptive', threshold: null };
  }
  const level = resolved === 'manual' && Number.isFinite(threshold) ? threshold : otsuThreshold(image);
  const out = new Uint8ClampedArray(image.data.length);
  for (let index = 0; index < image.data.length; index += 4) {
    const value = image.data[index] > level ? 255 : 0;
    out[index] = value;
    out[index + 1] = value;
    out[index + 2] = value;
    out[index + 3] = 255;
  }
  return {
    image: createImage(image.width, image.height, out),
    method: resolved === 'manual' ? 'manual' : 'otsu',
    threshold: level,
  };
}

export function isBinaryImage(image) {
  for (let index = 0; index < image.data.length; index += 4) {
    const value = image.data[index];
    if ((value !== 0 && value !== 255) || image.data[index + 1] !== value || image.data[index + 2] !== value) {
      return false;
    }
  }
  return true;
}

export function isGrayscaleImage(image) {
  for (let index = 0; index < image.data.length; index += 4) {
    if (image.data[index] !== image.data[index + 1] || image.data[index] !== image.data[index + 2]) return false;
  }
  return true;
}

function grayHistogram(image) {
  const histogram = new Array(256).fill(0);
  for (let index = 0; index < image.data.length; index += 4) histogram[image.data[index]] += 1;
  return histogram;
}

export function percentile(image, fraction) {
  const histogram = grayHistogram(image);
  const target = image.width * image.height * fraction;
  let seen = 0;
  for (let level = 0; level < 256; level += 1) {
    seen += histogram[level];
    if (seen >= target) return level;
  }
  return 255;
}

function integralImage(image) {
  const { width, height, data } = image;
  const stride = width + 1;
  const integral = new Float64Array(stride * (height + 1));
  for (let y = 0; y < height; y += 1) {
    let rowSum = 0;
    for (let x = 0; x < width; x += 1) {
      rowSum += data[(y * width + x) * 4];
      integral[(y + 1) * stride + x + 1] = integral[y * stride + x + 1] + rowSum;
    }
  }
  return { integral, stride };
}

// Mean blur of the grayscale channel using an integral image (cost is independent of the radius).
export function boxBlur(image, radius) {
  const { width, height } = image;
  const { integral, stride } = integralImage(image);
  const out = new Uint8ClampedArray(image.data.length);
  for (let y = 0; y < height; y += 1) {
    const y0 = Math.max(0, y - radius);
    const y1 = Math.min(height, y + radius + 1);
    for (let x = 0; x < width; x += 1) {
      const x0 = Math.max(0, x - radius);
      const x1 = Math.min(width, x + radius + 1);
      const sum = integral[y1 * stride + x1] - integral[y0 * stride + x1]
        - integral[y1 * stride + x0] + integral[y0 * stride + x0];
      const value = Math.round(sum / ((x1 - x0) * (y1 - y0)));
      const target = (y * width + x) * 4;
      out[target] = value;
      out[target + 1] = value;
      out[target + 2] = value;
      out[target + 3] = 255;
    }
  }
  return createImage(width, height, out);
}

// Divides by a large-scale background estimate so shadows and uneven lighting become flat paper.
export function flattenBackground(image) {
  const radius = Math.max(8, Math.round(Math.min(image.width, image.height) / 10));
  const background = boxBlur(image, radius);
  const out = new Uint8ClampedArray(image.data.length);
  for (let index = 0; index < image.data.length; index += 4) {
    const base = Math.max(background.data[index], 1);
    // Normalizing against the local mean keeps dark ink dark while lifting shadowed paper.
    const value = Math.min(255, Math.round((image.data[index] / base) * 235));
    out[index] = value;
    out[index + 1] = value;
    out[index + 2] = value;
    out[index + 3] = 255;
  }
  return createImage(image.width, image.height, out);
}

// A [1 2 1] smoothing kernel: it removes grain without deleting thin strokes, dots or checkbox marks.
export function reduceNoise(image) {
  const { width, height, data } = image;
  const horizontal = new Float32Array(width * height);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      const left = data[(y * width + Math.max(0, x - 1)) * 4];
      const middle = data[(y * width + x) * 4];
      const right = data[(y * width + Math.min(width - 1, x + 1)) * 4];
      horizontal[y * width + x] = (left + 2 * middle + right) / 4;
    }
  }
  const out = new Uint8ClampedArray(data.length);
  for (let y = 0; y < height; y += 1) {
    const up = Math.max(0, y - 1) * width;
    const down = Math.min(height - 1, y + 1) * width;
    for (let x = 0; x < width; x += 1) {
      const value = Math.round((horizontal[up + x] + 2 * horizontal[y * width + x] + horizontal[down + x]) / 4);
      const target = (y * width + x) * 4;
      out[target] = value;
      out[target + 1] = value;
      out[target + 2] = value;
      out[target + 3] = 255;
    }
  }
  return createImage(width, height, out);
}

// Unsharp mask: adds back the difference between the image and its blur.
export function sharpen(image, amount = 0.9, radius = 2) {
  const blurred = boxBlur(image, radius);
  const out = new Uint8ClampedArray(image.data.length);
  for (let index = 0; index < image.data.length; index += 4) {
    const value = Math.max(0, Math.min(255, Math.round(
      image.data[index] + amount * (image.data[index] - blurred.data[index]),
    )));
    out[index] = value;
    out[index + 1] = value;
    out[index + 2] = value;
    out[index + 3] = 255;
  }
  return createImage(image.width, image.height, out);
}

// Bilinear resampling. It interpolates existing pixels only; it never invents content.
export function resizeImage(image, outWidth, outHeight) {
  const out = new Uint8ClampedArray(outWidth * outHeight * 4);
  const scaleX = image.width / outWidth;
  const scaleY = image.height / outHeight;
  for (let y = 0; y < outHeight; y += 1) {
    const sy = Math.min(image.height - 1, Math.max(0, (y + 0.5) * scaleY - 0.5));
    const y0 = Math.floor(sy);
    const y1 = Math.min(image.height - 1, y0 + 1);
    const fy = sy - y0;
    for (let x = 0; x < outWidth; x += 1) {
      const sx = Math.min(image.width - 1, Math.max(0, (x + 0.5) * scaleX - 0.5));
      const x0 = Math.floor(sx);
      const x1 = Math.min(image.width - 1, x0 + 1);
      const fx = sx - x0;
      const target = (y * outWidth + x) * 4;
      for (let channel = 0; channel < 3; channel += 1) {
        const top = image.data[(y0 * image.width + x0) * 4 + channel] * (1 - fx)
          + image.data[(y0 * image.width + x1) * 4 + channel] * fx;
        const bottom = image.data[(y1 * image.width + x0) * 4 + channel] * (1 - fx)
          + image.data[(y1 * image.width + x1) * 4 + channel] * fx;
        out[target + channel] = Math.round(top * (1 - fy) + bottom * fy);
      }
      out[target + 3] = 255;
    }
  }
  return createImage(outWidth, outHeight, out);
}

export const MIN_OCR_WIDTH = 1500;
export const MAX_UPSCALE = 2;
export const MAX_OUTPUT_PIXELS = 6_000_000;

export function getUpscaleFactor(width, height) {
  if (width >= MIN_OCR_WIDTH) return 1;
  const wanted = Math.min(MAX_UPSCALE, MIN_OCR_WIDTH / width);
  return Math.max(1, Math.min(wanted, Math.sqrt(MAX_OUTPUT_PIXELS / (width * height))));
}

// Uses 120% brightness unless that would clip the paper and shrink the gap to faint ink.
export function chooseBrightness(image, preferred = DEFAULT_BRIGHTNESS) {
  const ink = percentile(image, 0.02);
  const paper = percentile(image, 0.6);
  const gap = Math.max(1, paper - ink);
  for (const multiplier of [preferred, 1.1, 1.0]) {
    if (multiplier > preferred) continue;
    const brightenedGap = Math.min(255, paper * multiplier) - Math.min(255, ink * multiplier);
    if (brightenedGap >= gap * 0.95) return multiplier;
  }
  return 1;
}

function solveLinearSystem(matrix, vector) {
  const size = vector.length;
  const rows = matrix.map((row, index) => [...row, vector[index]]);
  for (let column = 0; column < size; column += 1) {
    let pivot = column;
    for (let row = column + 1; row < size; row += 1) {
      if (Math.abs(rows[row][column]) > Math.abs(rows[pivot][column])) pivot = row;
    }
    if (Math.abs(rows[pivot][column]) < 1e-12) return null;
    [rows[column], rows[pivot]] = [rows[pivot], rows[column]];
    for (let row = 0; row < size; row += 1) {
      if (row === column) continue;
      const factor = rows[row][column] / rows[column][column];
      for (let k = column; k <= size; k += 1) rows[row][k] -= factor * rows[column][k];
    }
  }
  return rows.map((row, index) => row[size] / row[index]);
}

// Maps the output rectangle (0,0)-(w,h) onto the source quadrilateral [TL, TR, BR, BL].
function rectangleToQuadHomography(quad, width, height) {
  const destination = [[0, 0], [width, 0], [width, height], [0, height]];
  const matrix = [];
  const vector = [];
  destination.forEach(([x, y], index) => {
    const [u, v] = quad[index];
    matrix.push([x, y, 1, 0, 0, 0, -x * u, -y * u]);
    vector.push(u);
    matrix.push([0, 0, 0, x, y, 1, -x * v, -y * v]);
    vector.push(v);
  });
  return solveLinearSystem(matrix, vector);
}

export function warpPerspective(image, quad) {
  const distance = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);
  const width = Math.round(Math.max(distance(quad[0], quad[1]), distance(quad[3], quad[2])));
  const height = Math.round(Math.max(distance(quad[0], quad[3]), distance(quad[1], quad[2])));
  const h = width > 0 && height > 0 ? rectangleToQuadHomography(quad, width, height) : null;
  if (!h) return image;
  const out = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      const denominator = h[6] * x + h[7] * y + 1;
      const sx = (h[0] * x + h[1] * y + h[2]) / denominator;
      const sy = (h[3] * x + h[4] * y + h[5]) / denominator;
      const target = (y * width + x) * 4;
      if (sx < 0 || sy < 0 || sx > image.width - 1 || sy > image.height - 1) {
        out[target] = 255;
        out[target + 1] = 255;
        out[target + 2] = 255;
        out[target + 3] = 255;
        continue;
      }
      const x0 = Math.floor(sx);
      const y0 = Math.floor(sy);
      const x1 = Math.min(image.width - 1, x0 + 1);
      const y1 = Math.min(image.height - 1, y0 + 1);
      const fx = sx - x0;
      const fy = sy - y0;
      for (let channel = 0; channel < 3; channel += 1) {
        const top = image.data[(y0 * image.width + x0) * 4 + channel] * (1 - fx)
          + image.data[(y0 * image.width + x1) * 4 + channel] * fx;
        const bottom = image.data[(y1 * image.width + x0) * 4 + channel] * (1 - fx)
          + image.data[(y1 * image.width + x1) * 4 + channel] * fx;
        out[target + channel] = Math.round(top * (1 - fy) + bottom * fy);
      }
      out[target + 3] = 255;
    }
  }
  return createImage(width, height, out);
}

// Finds the bright paper region against a darker background. Returns null when the page already
// fills the frame (for example a flat scan) or when no reliable four-corner shape is found.
export function detectDocumentQuad(image) {
  const step = Math.max(1, Math.floor(Math.max(image.width, image.height) / 320));
  const width = Math.floor(image.width / step);
  const height = Math.floor(image.height / step);
  if (width < 20 || height < 20) return null;
  const small = createImage(width, height);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      const source = ((y * step) * image.width + x * step) * 4;
      const gray = Math.round(0.299 * image.data[source] + 0.587 * image.data[source + 1] + 0.114 * image.data[source + 2]);
      small.data.set([gray, gray, gray, 255], (y * width + x) * 4);
    }
  }
  const level = otsuThreshold(small);
  const bright = new Uint8Array(width * height);
  let brightCount = 0;
  for (let index = 0; index < width * height; index += 1) {
    if (small.data[index * 4] > level) {
      bright[index] = 1;
      brightCount += 1;
    }
  }
  const brightFraction = brightCount / (width * height);
  if (brightFraction < 0.2 || brightFraction > 0.97) return null;

  let borderBright = 0;
  let borderTotal = 0;
  for (let x = 0; x < width; x += 1) {
    borderBright += bright[x] + bright[(height - 1) * width + x];
    borderTotal += 2;
  }
  for (let y = 0; y < height; y += 1) {
    borderBright += bright[y * width] + bright[y * width + width - 1];
    borderTotal += 2;
  }
  // A mostly bright border means there is no contrasting background to separate the page from.
  if (borderBright / borderTotal > 0.5) return null;

  const labels = new Int32Array(width * height);
  let best = { label: 0, size: 0 };
  let nextLabel = 0;
  const stack = new Int32Array(width * height);
  for (let start = 0; start < width * height; start += 1) {
    if (!bright[start] || labels[start]) continue;
    nextLabel += 1;
    let top = 0;
    let size = 0;
    stack[top++] = start;
    labels[start] = nextLabel;
    while (top > 0) {
      const current = stack[--top];
      size += 1;
      const x = current % width;
      const y = (current - x) / width;
      if (x > 0 && bright[current - 1] && !labels[current - 1]) { labels[current - 1] = nextLabel; stack[top++] = current - 1; }
      if (x < width - 1 && bright[current + 1] && !labels[current + 1]) { labels[current + 1] = nextLabel; stack[top++] = current + 1; }
      if (y > 0 && bright[current - width] && !labels[current - width]) { labels[current - width] = nextLabel; stack[top++] = current - width; }
      if (y < height - 1 && bright[current + width] && !labels[current + width]) { labels[current + width] = nextLabel; stack[top++] = current + width; }
    }
    if (size > best.size) best = { label: nextLabel, size };
  }
  if (best.size < width * height * 0.25) return null;

  const corners = [
    { x: 0, y: 0, score: Infinity },
    { x: 0, y: 0, score: -Infinity },
    { x: 0, y: 0, score: -Infinity },
    { x: 0, y: 0, score: Infinity },
  ];
  let touchedSides = 0;
  const touches = [false, false, false, false];
  for (let index = 0; index < width * height; index += 1) {
    if (labels[index] !== best.label) continue;
    const x = index % width;
    const y = (index - x) / width;
    const sum = x + y;
    const difference = x - y;
    if (sum < corners[0].score) corners[0] = { x, y, score: sum };
    if (difference > corners[1].score) corners[1] = { x, y, score: difference };
    if (sum > corners[2].score) corners[2] = { x, y, score: sum };
    if (difference < corners[3].score) corners[3] = { x, y, score: difference };
    if (x === 0) touches[0] = true;
    if (x === width - 1) touches[1] = true;
    if (y === 0) touches[2] = true;
    if (y === height - 1) touches[3] = true;
  }
  touchedSides = touches.filter(Boolean).length;
  const points = corners.map(({ x, y }) => [x, y]);
  let area = 0;
  for (let index = 0; index < 4; index += 1) {
    const [x1, y1] = points[index];
    const [x2, y2] = points[(index + 1) % 4];
    area += x1 * y2 - x2 * y1;
  }
  area = Math.abs(area) / 2;
  if (area < width * height * 0.25 || area > width * height * 0.98) return null;
  const fill = best.size / area;
  // A real page fills almost its whole bounding quadrilateral; anything else is a noisy shape.
  if (fill < 0.8) return null;
  return {
    quad: points.map(([x, y]) => [Math.min(image.width - 1, (x + 0.5) * step), Math.min(image.height - 1, (y + 0.5) * step)]),
    fill,
    touchedSides,
    cutOff: touchedSides >= 2 && fill < 0.9,
  };
}

// Mean Laplacian response after reducing to a comparable scale; low values mean a blurred image.
export function measureSharpness(image) {
  const factor = Math.max(1, Math.floor(image.width / 900));
  const width = Math.floor(image.width / factor);
  const height = Math.floor(image.height / factor);
  if (width < 3 || height < 3) return 0;
  const gray = new Float32Array(width * height);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      let sum = 0;
      for (let dy = 0; dy < factor; dy += 1) {
        for (let dx = 0; dx < factor; dx += 1) {
          sum += image.data[((y * factor + dy) * image.width + x * factor + dx) * 4];
        }
      }
      gray[y * width + x] = sum / (factor * factor);
    }
  }
  let total = 0;
  let totalSquare = 0;
  let count = 0;
  for (let y = 1; y < height - 1; y += 1) {
    for (let x = 1; x < width - 1; x += 1) {
      const index = y * width + x;
      const laplacian = 4 * gray[index] - gray[index - 1] - gray[index + 1] - gray[index - width] - gray[index + width];
      total += laplacian;
      totalSquare += laplacian * laplacian;
      count += 1;
    }
  }
  const mean = total / count;
  return totalSquare / count - mean * mean;
}

function borderInkRatio(image, band) {
  const sides = [0, 0, 0, 0];
  const totals = [0, 0, 0, 0];
  const bandX = Math.max(1, Math.round(image.width * band));
  const bandY = Math.max(1, Math.round(image.height * band));
  for (let y = 0; y < image.height; y += 1) {
    for (let x = 0; x < image.width; x += 1) {
      const dark = image.data[(y * image.width + x) * 4] < 128 ? 1 : 0;
      if (x < bandX) { sides[0] += dark; totals[0] += 1; }
      if (x >= image.width - bandX) { sides[1] += dark; totals[1] += 1; }
      if (y < bandY) { sides[2] += dark; totals[2] += 1; }
      if (y >= image.height - bandY) { sides[3] += dark; totals[3] += 1; }
    }
  }
  return Math.max(...sides.map((count, index) => (totals[index] ? count / totals[index] : 0)));
}

export const QUALITY_LIMITS = {
  sharpnessWarn: 40,
  sharpnessFail: 8,
  contrastWarn: 70,
  contrastFail: 30,
  darkWarn: 110,
  borderInkWarn: 0.12,
  inkMin: 0.002,
  inkMax: 0.6,
  minShortSide: 400,
};

// Reads the source (cropped, grayscale) and the final OCR image. Status 'unreadable' asks for a new upload.
export function assessImageQuality(source, final, context = {}) {
  const issues = [];
  const add = (code, severity, message) => issues.push({ code, severity, message });
  const ink = percentile(source, 0.02);
  const paper = percentile(source, 0.9);
  const contrast = paper - ink;
  const histogram = grayHistogram(source);
  const pixels = source.width * source.height;
  const meanBrightness = histogram.reduce((sum, count, level) => sum + count * level, 0) / pixels;
  const sharpness = measureSharpness(source);
  const threshold = otsuThreshold(source);
  let dark = 0;
  for (let level = 0; level <= threshold; level += 1) dark += histogram[level];
  const inkRatio = dark / pixels;
  const borderInk = borderInkRatio(final, 0.012);
  const shortSide = Math.min(context.originalSize?.width || source.width, context.originalSize?.height || source.height);

  if (shortSide < QUALITY_LIMITS.minShortSide) {
    add('resolution', 'fail', 'The image resolution is too low to read the certificate. Upload a larger, clearer image.');
  }
  if (inkRatio < QUALITY_LIMITS.inkMin || inkRatio > QUALITY_LIMITS.inkMax) {
    add('no-text', 'fail', 'No readable printed text was detected. Upload a clearer image of the certificate.');
  }
  if (contrast < QUALITY_LIMITS.contrastFail) {
    add('contrast', 'fail', 'The text barely stands out from the background. Upload a clearer image with better lighting.');
  } else if (contrast < QUALITY_LIMITS.contrastWarn) {
    add('contrast', 'warn', 'Text contrast is low. Faint handwriting may not be recognized.');
  }
  if (sharpness < QUALITY_LIMITS.sharpnessFail) {
    add('blur', 'fail', 'The image is too blurry to read. Upload a sharper photo or scan.');
  } else if (sharpness < QUALITY_LIMITS.sharpnessWarn) {
    add('blur', 'warn', 'The image looks blurry. A sharper photo or scan will extract more accurately.');
  }
  if (meanBrightness < QUALITY_LIMITS.darkWarn) {
    add('dark', 'warn', 'The image is dark. Retake it with more light if the extraction looks incomplete.');
  }
  if (borderInk > QUALITY_LIMITS.borderInkWarn && context.cropApplied === false) {
    add('cropped', 'warn', 'Text touches the edge of the image. Part of the certificate may be cut off.');
  }
  if (context.documentCutOff) {
    add('incomplete', 'warn', 'An edge or corner of the document appears to be outside the photo. Retake it with the whole page visible.');
  }
  if (context.landscape) {
    add('orientation', 'warn', 'The document does not look upright. Choose the correct orientation if the extraction is wrong.');
  }
  const status = issues.some((issue) => issue.severity === 'fail')
    ? 'unreadable'
    : issues.length ? 'warning' : 'good';
  return {
    status,
    issues,
    metrics: {
      meanBrightness: Math.round(meanBrightness),
      contrast,
      sharpness: Math.round(sharpness * 10) / 10,
      inkRatio: Math.round(inkRatio * 10000) / 10000,
      borderInkRatio: Math.round(borderInk * 10000) / 10000,
    },
  };
}

function downscaleGray(image, maxSide = 500) {
  const step = Math.max(1, Math.floor(Math.max(image.width, image.height) / maxSide));
  const width = Math.floor(image.width / step);
  const height = Math.floor(image.height / step);
  const small = createImage(width, height);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      const source = ((y * step) * image.width + x * step) * 4;
      const gray = Math.round(0.299 * image.data[source] + 0.587 * image.data[source + 1] + 0.114 * image.data[source + 2]);
      small.data.set([gray, gray, gray, 255], (y * width + x) * 4);
    }
  }
  return { small, step };
}

// Rotates by a small angle (degrees, positive = clockwise) keeping the canvas size; uncovered corners become white.
export function rotateByAngle(image, degrees) {
  const radians = (degrees * Math.PI) / 180;
  const cos = Math.cos(radians);
  const sin = Math.sin(radians);
  const out = createImage(image.width, image.height);
  out.data.fill(255);
  const cx = (image.width - 1) / 2;
  const cy = (image.height - 1) / 2;
  for (let y = 0; y < image.height; y += 1) {
    for (let x = 0; x < image.width; x += 1) {
      const dx = x - cx;
      const dy = y - cy;
      const sx = Math.round(cx + dx * cos + dy * sin);
      const sy = Math.round(cy - dx * sin + dy * cos);
      if (sx < 0 || sy < 0 || sx >= image.width || sy >= image.height) continue;
      const from = (sy * image.width + sx) * 4;
      out.data.set(image.data.subarray(from, from + 4), (y * image.width + x) * 4);
    }
  }
  return out;
}

// Estimates the skew of text lines (degrees) by finding the angle that makes ink rows most distinct.
export function estimateSkew(image, maxDegrees = 6) {
  const { small } = downscaleGray(image, 500);
  const level = otsuThreshold(small);
  const dark = [];
  for (let index = 0; index < small.width * small.height; index += 1) {
    if (small.data[index * 4] <= level) dark.push(index % small.width, Math.floor(index / small.width));
  }
  if (dark.length < 400) return { angle: 0, reliable: false };
  const diagonal = Math.ceil(Math.hypot(small.width, small.height));
  const score = (angle) => {
    const radians = (angle * Math.PI) / 180;
    const cos = Math.cos(radians);
    const sin = Math.sin(radians);
    const bins = new Float64Array(diagonal * 2 + 2);
    for (let index = 0; index < dark.length; index += 2) {
      bins[Math.round(dark[index + 1] * cos - dark[index] * sin) + diagonal] += 1;
    }
    return bins.reduce((sum, count) => sum + count * count, 0);
  };
  let best = { angle: 0, value: score(0) };
  const flat = best.value;
  for (let angle = -maxDegrees; angle <= maxDegrees; angle += 0.5) {
    const value = score(angle);
    if (value > best.value) best = { angle, value };
  }
  for (let angle = best.angle - 0.4; angle <= best.angle + 0.4; angle += 0.1) {
    const value = score(angle);
    if (value > best.value) best = { angle, value };
  }
  const gain = best.value / flat;
  // The correction is rotation of the page by +angle to level the text.
  return { angle: best.angle, reliable: gain > 1.04 && Math.abs(best.angle) >= 0.4 && Math.abs(best.angle) < maxDegrees, gain };
}

// Finds the printed area (ignoring page margins and isolated specks) from ink positions.
export function detectContentBounds(image) {
  const { small, step } = downscaleGray(image, 500);
  const level = otsuThreshold(small);
  const columns = new Uint32Array(small.width);
  const rows = new Uint32Array(small.height);
  let total = 0;
  for (let y = 0; y < small.height; y += 1) {
    for (let x = 0; x < small.width; x += 1) {
      if (small.data[(y * small.width + x) * 4] <= level) {
        columns[x] += 1;
        rows[y] += 1;
        total += 1;
      }
    }
  }
  if (total < 300) return null;
  const edge = (counts, fromEnd) => {
    const limit = total * 0.004;
    let sum = 0;
    for (let index = 0; index < counts.length; index += 1) {
      const position = fromEnd ? counts.length - 1 - index : index;
      sum += counts[position];
      if (sum > limit) return position;
    }
    return fromEnd ? counts.length - 1 : 0;
  };
  const x0 = edge(columns, false);
  const x1 = edge(columns, true) + 1;
  const y0 = edge(rows, false);
  const y1 = edge(rows, true) + 1;
  const bounds = {
    x: x0 * step,
    y: y0 * step,
    width: Math.min(image.width - x0 * step, (x1 - x0) * step),
    height: Math.min(image.height - y0 * step, (y1 - y0) * step),
  };
  const coverage = (bounds.width * bounds.height) / (image.width * image.height);
  return coverage >= 0.35 && bounds.width > 100 && bounds.height > 100 ? bounds : null;
}

// Pixel-only detection cannot reliably locate the labelled sections (the printed rules are often faint or broken in
// photographs, and a crop that starts below Item 1 would remove required fields), so the whole page is retained.
// The CHILD, MOTHER and FATHER regions are instead derived from Azure's word polygons after recognition.
export function getLayoutCrop(image, { mode = 'auto', crop = PSA_UPRIGHT_CROP } = {}) {
  const whole = { x: 0, y: 0, width: image.width, height: image.height };
  if (mode === 'full' || !crop) return { rectangle: whole, applied: false, layoutDetected: false, bounds: null };
  const bounds = detectContentBounds(image);
  return { rectangle: whole, applied: false, layoutDetected: false, bounds };
}

// Returns a function reporting the dark-pixel ratio inside a box (output-image coordinates), or null if off-image.
export function createInkSampler(image, darkLevel = 140) {
  return (box) => {
    const x0 = Math.max(0, Math.floor(box.x0));
    const x1 = Math.min(image.width, Math.ceil(box.x1));
    const y0 = Math.max(0, Math.floor(box.y0));
    const y1 = Math.min(image.height, Math.ceil(box.y1));
    if (x1 - x0 < 3 || y1 - y0 < 3) return null;
    let dark = 0;
    for (let y = y0; y < y1; y += 1) {
      for (let x = x0; x < x1; x += 1) {
        if (image.data[(y * image.width + x) * 4] < darkLevel) dark += 1;
      }
    }
    return dark / ((x1 - x0) * (y1 - y0));
  };
}

const SHARPEN_AMOUNT = 0.25;
const LOW_CONTRAST_SPREAD = 110;
// Grayscale is the default; thresholding must clearly beat the gentler versions to be chosen.
const CANDIDATE_BIAS = { A: 0, B: 0.02, C: 0.03, D: -0.1 };

// Contrast, ink share and strong-edge share, used to compare candidates without trusting a single number.
export function measureCandidate(image) {
  const spread = percentile(image, 0.98) - percentile(image, 0.02);
  const limit = Math.max(12, spread * 0.2);
  const { width, height, data } = image;
  let edges = 0;
  let samples = 0;
  let crushed = 0;
  const otsu = otsuThreshold(image);
  let ink = 0;
  for (let y = 1; y < height - 1; y += 2) {
    for (let x = 1; x < width - 1; x += 2) {
      const index = (y * width + x) * 4;
      const gradient = Math.abs(data[index + 4] - data[index - 4])
        + Math.abs(data[index + width * 4] - data[index - width * 4]);
      if (gradient > limit) edges += 1;
      if (data[index] <= otsu) ink += 1;
      if (data[index] <= 2) crushed += 1;
      samples += 1;
    }
  }
  const total = Math.max(1, samples);
  return { spread, edges: edges / total, ink: ink / total, crushed: crushed / total };
}

// 0..1. Rewards contrast, keeping the original amount of ink and edges, and penalises crushed (merged) black.
export function scoreCandidate(metrics, reference) {
  const ratioScore = (value, base, weight = 1) => {
    if (!base) return value ? 0 : 1;
    return 1 - Math.min(1, Math.abs(Math.log(Math.max(value, 1e-4) / base)) * weight);
  };
  const contrastScore = Math.min(1, metrics.spread / 180);
  const edgeScore = ratioScore(metrics.edges, reference.edges);
  const inkScore = ratioScore(metrics.ink, reference.ink, 1.5);
  const crushScore = 1 - Math.min(1, metrics.crushed / Math.max(metrics.ink, 0.005));
  return 0.3 * contrastScore + 0.3 * edgeScore + 0.25 * inkScore + 0.15 * crushScore;
}

// Runs the full pipeline and returns every intermediate stage plus verified metadata.
export function processBirthCertificatePixels(image, {
  rotation = null,
  brightness = DEFAULT_BRIGHTNESS,
  contrast = DEFAULT_CONTRAST,
  threshold = {},
  crop = PSA_UPRIGHT_CROP,
  cropMode = 'auto',
  perspective = true,
  deskew = true,
  variant = 'auto',
  debug = false,
} = {}) {
  const operations = [];
  const detection = perspective ? detectDocumentQuad(image) : null;
  const corrected = detection && !detection.cutOff ? warpPerspective(image, detection.quad) : image;
  if (detection && corrected !== image) operations.push('perspective');

  const appliedRotation = rotation === null || rotation === undefined
    ? getAutoRotation(corrected.width, corrected.height)
    : normalizeRotation(rotation);
  let rotated = rotateImage(corrected, appliedRotation);
  if (appliedRotation !== 0) operations.push('rotation');

  let deskewAngle = 0;
  if (deskew) {
    const skew = estimateSkew(rotated);
    if (skew.reliable) {
      rotated = rotateByAngle(rotated, skew.angle);
      deskewAngle = skew.angle;
      operations.push('deskew');
    }
  }

  const layout = getLayoutCrop(rotated, { mode: cropMode, crop });
  const cropApplied = layout.applied;
  const cropRectangle = layout.rectangle;
  const cropped = cropApplied ? cropImage(rotated, cropRectangle) : rotated;
  if (cropApplied) operations.push('crop');

  // One modest resample of the cropped region (never to the preview size); everything below works from it.
  const originalBinary = isBinaryImage(image);
  const factor = originalBinary ? 1 : getUpscaleFactor(cropped.width, cropped.height);
  const base = factor > 1
    ? resizeImage(cropped, Math.round(cropped.width * factor), Math.round(cropped.height * factor))
    : cropped;
  if (factor > 1) operations.push('upscale');
  const sourceIsGrayscale = isGrayscaleImage(base);
  const sourceGray = sourceIsGrayscale ? base : toGrayscale(base);
  const uneven = !originalBinary && hasUnevenLighting(sourceGray);
  const enhancementSource = uneven ? flattenBackground(sourceGray) : sourceGray;
  const brightnessUsed = chooseBrightness(enhancementSource, Math.min(1.2, brightness));
  const reference = measureCandidate(sourceGray);

  // A: orientation-corrected, cropped original. B: grayscale + mild brightness.
  // C: B + mild contrast (and minimal sharpening only when the image is soft). D: adaptive threshold, only when it can help.
  const candidates = { A: { image: base, methods: [], brightness: 1, contrast: 1 } };
  const commonMethods = [
    ...(!sourceIsGrayscale ? ['grayscale'] : []),
    ...(uneven ? ['shadow-removal'] : []),
    ...(brightnessUsed !== 1 ? ['brightness'] : []),
  ];
  const gentle = adjustBrightness(enhancementSource, brightnessUsed, 1);
  candidates.B = { image: gentle, methods: commonMethods, brightness: brightnessUsed, contrast: 1 };
  const mildContrast = reference.spread < LOW_CONTRAST_SPREAD ? Math.min(1.1, contrast) : 1;
  let contrasted = adjustBrightness(enhancementSource, brightnessUsed, mildContrast);
  const methodsC = [...commonMethods, ...(mildContrast !== 1 ? ['contrast'] : [])];
  if (measureSharpness(contrasted) < QUALITY_LIMITS.sharpnessWarn) {
    contrasted = sharpen(contrasted, SHARPEN_AMOUNT, 1);
    methodsC.push('sharpen');
  }
  candidates.C = { image: contrasted, methods: methodsC, brightness: brightnessUsed, contrast: mildContrast };

  const lowContrast = reference.spread < LOW_CONTRAST_SPREAD;
  let binarized = null;
  if (variant === 'binary' || (!originalBinary && (uneven || lowContrast))) {
    binarized = binarize(contrasted, threshold);
    candidates.D = { image: binarized.image, methods: [...methodsC, 'adaptive-threshold'], brightness: brightnessUsed, contrast: mildContrast };
  }
  // Every candidate is scored against the unprocessed grayscale reference, so processing that hurts loses to the original.
  Object.values(candidates).forEach((candidate) => {
    candidate.score = scoreCandidate(measureCandidate(candidate.image === base ? toGrayscale(base) : candidate.image), reference);
  });
  const forced = { corrected: ['A'], grayscale: ['B', 'C'], binary: ['D'] }[variant];
  const pool = (forced || Object.keys(candidates)).filter((key) => candidates[key]);
  const selected = variant === 'auto' && originalBinary ? 'A' : pool.reduce((best, key) => (
    candidates[key].score + (sourceIsGrayscale ? (key === 'A' ? 0.02 : key === 'D' ? -0.1 : 0) : CANDIDATE_BIAS[key])
      > candidates[best].score + (sourceIsGrayscale ? (best === 'A' ? 0.02 : best === 'D' ? -0.1 : 0) : CANDIDATE_BIAS[best]) ? key : best
  ), pool[0]);
  const output = candidates[selected].image;
  operations.push(...candidates[selected].methods.filter((method) => !operations.includes(method)));
  const binaryUsable = selected === 'D';

  let legacy = null;
  if (debug) {
    // The previous aggressive pipeline, rebuilt only for the development comparison.
    legacy = binarize(sharpen(adjustBrightness(reduceNoise(sourceGray), brightnessUsed, contrast)), threshold).image;
  }

  const quality = assessImageQuality(sourceGray, output, {
    originalSize: { width: image.width, height: image.height },
    cropApplied,
    documentCutOff: Boolean(detection?.cutOff),
    landscape: rotated.width > rotated.height * 1.3 && cropApplied,
  });

  return {
    stages: {
      rotated,
      cropped,
      grayscale: sourceGray,
      enhanced: candidates.C.image,
      ...(legacy ? { legacy } : {}),
      output,
    },
    quality,
    metadata: {
      operations,
      rotation: appliedRotation,
      originalSize: { width: image.width, height: image.height },
      perspectiveCorrected: operations.includes('perspective'),
      cropApplied,
      cropRectangle,
      cropMode,
      layoutDetected: layout.layoutDetected,
      contentBounds: layout.bounds,
      deskewAngle,
      documentQuad: detection
        ? detection.quad.map(([x, y]) => [x / image.width, y / image.height])
        : null,
      upscaleFactor: Math.round(factor * 100) / 100,
      unevenLighting: uneven,
      processedSize: { width: output.width, height: output.height },
      grayscale: isGrayscaleImage(output),
      sourceGrayscale: isGrayscaleImage(image),
      sourceBinary: originalBinary,
      brightness: candidates[selected].brightness,
      contrast: candidates[selected].contrast ?? 1,
      selectedCandidate: selected,
      candidates: Object.fromEntries(Object.entries(candidates).map(([key, candidate]) => [key, {
        score: Math.round(candidate.score * 1000) / 1000,
        methods: candidate.methods,
        size: { width: candidate.image.width, height: candidate.image.height },
      }])),
      thresholdMethod: binarized ? binarized.method : null,
      thresholdValue: binarized ? binarized.threshold : null,
      binaryUsed: binaryUsable,
      binaryVerified: binaryUsable ? isBinaryImage(output) : false,
    },
  };
}
