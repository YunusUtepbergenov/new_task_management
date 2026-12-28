/**
 * Keeps a Bootstrap modal open while someone uses a select2 list inside it.
 *
 * select2 opens its list on mouse press, right against the field. If the button is released over
 * the list, the browser sends the click to the nearest element holding both, the .modal itself,
 * which Bootstrap takes for a click on the backdrop. Clicking outside, or pressing Escape, only to
 * close the list closed the modal as well.
 *
 * So a click closes a modal only if it was also pressed on the backdrop and no list was open, and
 * Escape closes an open list first.
 */
(function () {
    let pressedOn = null;
    let listOpenOnPress = false;
    let keepModalOpen = false;

    const isListOpen = () => document.querySelector('.select2-container--open') !== null;

    // Bootstrap closes the modal while handling the same event, so this only has to last that long.
    const keepOpenDuringThisEvent = () => {
        keepModalOpen = true;
        setTimeout(() => { keepModalOpen = false; }, 0);
    };

    // Capture phase: these run before select2 opens or closes its list.
    document.addEventListener('mousedown', (event) => {
        pressedOn = event.target;
        listOpenOnPress = isListOpen();
    }, true);

    document.addEventListener('click', (event) => {
        const onBackdrop = event.target instanceof Element && event.target.classList.contains('modal');

        if (onBackdrop && (pressedOn !== event.target || listOpenOnPress)) {
            keepOpenDuringThisEvent();
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isListOpen()) {
            keepOpenDuringThisEvent();
        }
    }, true);

    jQuery(document).on('hide.bs.modal', (event) => {
        if (keepModalOpen) {
            event.preventDefault();
        }
    });
})();
