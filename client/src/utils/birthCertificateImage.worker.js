import { createImage, processBirthCertificatePixels } from './birthCertificateImage.js';

// Runs the heavy pixel pipeline off the main thread so the page stays responsive during enhancement.
self.onmessage = ({ data }) => {
  const { id, width, height, buffer, options, includeDebug } = data;
  try {
    const result = processBirthCertificatePixels(
      createImage(width, height, new Uint8ClampedArray(buffer)),
      options,
    );
    const stages = includeDebug ? result.stages : { output: result.stages.output };
    const transfer = [...new Set(Object.values(stages).map((stage) => stage.data.buffer))];
    self.postMessage({ id, stages, quality: result.quality, metadata: result.metadata }, transfer);
  } catch (error) {
    self.postMessage({ id, error: error?.message || 'Image processing failed.' });
  }
};
