(() => {
    document.querySelectorAll('[data-cfp-google-review]').forEach((component) => {
        const button = component.querySelector('button');
        const text = component.querySelector('textarea');
        const status = component.querySelector('[role="status"]');
        const link = component.querySelector('[data-cfp-review-target] a');

        button.hidden = false;
        button.addEventListener('click', async () => {
            const currentText = text.value;
            text.focus();
            text.select();
            text.setSelectionRange(0, currentText.length);
            let copied = false;
            try {
                // A synchronous copy retains the original gesture for opening the tab.
                copied = document.execCommand('copy');
            } catch {
                // The Clipboard API remains available in supporting secure contexts.
            }
            if (!copied && navigator.clipboard) {
                try {
                    await navigator.clipboard.writeText(currentText);
                    copied = true;
                } catch {
                    // Preserve the selection for manual copying.
                }
            }
            if (copied) {
                status.textContent = 'Text kopiert. Fügen Sie ihn bei Google ein. Falls sich kein neuer Tab öffnet, nutzen Sie den Google-Link unten.';
                link.click();
            } else {
                status.textContent = 'Kopieren Sie den markierten Text und öffnen Sie anschließend den Google-Link unten.';
            }
        });
    });
})();
