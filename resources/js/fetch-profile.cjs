const Scrapy = require('@imperatrona/onlyfans-scraper');
const axios = require('axios');

axios.defaults.maxContentLength = 1024 * 1024;
axios.defaults.maxRedirects = 0;

async function fetchProfile(username) {
    const profile = await new Scrapy().getUser(username);
    const payload = JSON.stringify(profile);

    if (Buffer.byteLength(payload) > axios.defaults.maxContentLength) {
        throw new Error('Response too large');
    }

    process.stdout.write(payload);
}

fetchProfile(process.argv[2]).catch((error) => {
    process.stderr.write(String(error.response?.status ?? 0));
    process.exitCode = 1;
});
