(() => {
    const select = document.querySelector<HTMLSelectElement>(
        "#room-lock-type"
    );

    const field = document.querySelector<HTMLElement>(
        "#room-password-field"
    );

    const input = field?.querySelector<HTMLInputElement>(
        'input[name="room_password"]'
    );

    if (!select || !field || !input) return;

    const sync = () => {
        const locked = select.value === "locked";

        field.hidden = !locked;
        input.disabled = !locked;
        input.required = locked;

        if (!locked) {
            input.value = "";
        }
    };

    select.addEventListener("change", sync);
    window.addEventListener("pageshow", sync);

    sync();
})();
