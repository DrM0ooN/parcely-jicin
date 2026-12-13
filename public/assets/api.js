// Talks to the PHP backend. Every endpoint answers with JSON, errors included.

/**
 * @param {string} path for example "/api/meta"
 * @param {AbortSignal} [signal] lets the caller give up on an answer it no longer needs
 * @returns {Promise<object>}
 */
export async function getJson(path, signal) {
    const response = await fetch(path, {headers: {Accept: 'application/json'}, signal});

    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }

    return response.json();
}
