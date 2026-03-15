/**
 * @author Iulian Ceapa <dev@webspecto.com>
 * @copyright © 2023-2026 WebSpecto.
 */

document.addEventListener('DOMContentLoaded', function () {
    document.querySelector('.btn-copy-url')?.addEventListener('click', function () {
        const url = this.dataset.url;
        console.log(url);

        navigator.clipboard.writeText(url).then(() => {
            this.textContent = 'Copied!';
            setTimeout(() => this.textContent = 'Copy', 1500);
        });
    });
});