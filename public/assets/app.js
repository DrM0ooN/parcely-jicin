'use strict';

// Placeholder for step 1: proves that the page can reach the PHP backend.
// The map replaces this file in a later step.
const healthEl = document.getElementById('health');

fetch('/api/health')
    .then((response) => {
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
    })
    .then((health) => {
        const data = health.dataImported ? 'data jsou naimportována' : 'data zatím nejsou naimportována';
        healthEl.textContent = `Backend odpovídá (PHP ${health.php}), ${data}.`;
        healthEl.classList.add('status--ok');
    })
    .catch((error) => {
        healthEl.textContent = `Backend neodpovídá: ${error.message}`;
        healthEl.classList.add('status--error');
    });
