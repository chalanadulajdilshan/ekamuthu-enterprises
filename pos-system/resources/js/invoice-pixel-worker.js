import { processPage } from './invoice-pixels.js';

self.onmessage = ({ data }) => {
    const result = processPage(data);
    self.postMessage(result, result.data ? [result.data.buffer] : []);
};
