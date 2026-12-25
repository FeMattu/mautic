// Forms of dangerous operations are sent once their button was held down.
document.addEventListener('mautic:hold-to-confirm:confirm', (event) => {
    event.target.closest('form[data-submit-on-hold]')?.submit();
});
