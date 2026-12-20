const Scrapy = require('@imperatrona/onlyfans-scraper');
const axios = require('axios');

const maxBytes = Number(process.argv[3]);
if (!Number.isSafeInteger(maxBytes) || maxBytes < 1) {
    throw new Error('Invalid profile response size limit');
}

axios.defaults.maxContentLength = maxBytes;
axios.defaults.maxRedirects = 0;

async function fetchProfile(username) {
    const profile = await new Scrapy().getUser(username);
    const payload = JSON.stringify(profile);

    if (Buffer.byteLength(payload) > maxBytes) {
        throw new Error('Response too large');
    }

    process.stdout.write(payload);
}

fetchProfile(process.argv[2]).catch((error) => {
    const transient = ['ETIMEDOUT', 'ECONNRESET', 'ECONNABORTED', 'EAI_AGAIN', 'ECONNREFUSED'];
    process.stderr.write(transient.includes(error.code) ? 'NETWORK_ERROR' : String(error.response?.status ?? 0));
    process.exitCode = 1;
});
