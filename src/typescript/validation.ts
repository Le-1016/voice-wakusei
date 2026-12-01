(() => {
    type Field = HTMLInputElement
        | HTMLTextAreaElement
        | HTMLSelectElement;

    let serial = 0;
    let firstInvalid: Field | null = null;

    function isField(el: unknown): el is Field {
        return el instanceof HTMLInputElement
            || el instanceof HTMLTextAreaElement
            || el instanceof HTMLSelectElement;
    }

    function fieldName(field: Field): string {
        const label = field.labels?.[0];

        const name = label
            ? Array.from(label.childNodes)
                .filter(n => n.nodeType === Node.TEXT_NODE)
                .map(n => n.textContent ?? "")
                .join("").trim()
            : "";

        if (name === "確認") {
            return "確認用パスワード";
        }

        return name
            || field.getAttribute("aria-label")
            || field.getAttribute("placeholder")
            || "この項目";
    }

    function showError(field: Field): void {
        field.classList.add("validation-invalid");
        field.setAttribute("aria-invalid", "true");

        let id = field.dataset.validationError;
        let warning = id
            ? document.getElementById(id)
            : null;

        if (!warning) {
            warning = document.createElement("span");
            id = "validation-error-" + (++serial);

            warning.id = id;
            warning.className = "validation-warning";

            field.dataset.validationError = id;
            field.insertAdjacentElement("afterend", warning);

            const described = field.getAttribute(
                "aria-describedby"
            ) || "";

            field.setAttribute(
                "aria-describedby",
                (described + " " + id).trim()
            );
        }

        warning.textContent = field.validity.valueMissing
            ? fieldName(field) + "を入力してください。"
            : field.validationMessage;
    }

    function clearError(field: Field): void {
        const id = field.dataset.validationError;

        if (!id) return;

        document.getElementById(id)?.remove();

        field.classList.remove("validation-invalid");
        field.removeAttribute("aria-invalid");

        const described = (
            field.getAttribute("aria-describedby") || ""
        ).split(/\s+/).filter(v => v && v !== id);

        if (described.length) {
            field.setAttribute(
                "aria-describedby", described.join(" ")
            );
        } else {
            field.removeAttribute("aria-describedby");
        }

        delete field.dataset.validationError;
    }

    document.addEventListener("invalid", event => {
        const field = event.target;

        if (!isField(field)) return;

        event.preventDefault();
        showError(field);

        if (!firstInvalid) {
            firstInvalid = field;

            window.setTimeout(() => {
                firstInvalid?.focus();
                firstInvalid = null;
            }, 0);
        }
    }, true);

    function recheck(event: Event): void {
        const field = event.target;

        if (!isField(field)) return;
        if (!field.dataset.validationError) return;

        if (field.validity.valid) {
            clearError(field);
        } else {
            showError(field);
        }
    }

    document.addEventListener("input", recheck);
    document.addEventListener("change", recheck);
})();

// Registration password checklist

(() => {
    const action = document.querySelector<HTMLInputElement>(
        'input[name="action"][value="register"]'
    );

    const form = action?.form;
    if (!form) return;

    const pw = form.querySelector<HTMLInputElement>(
        'input[name="password"]'
    );

    const confirm = form.querySelector<HTMLInputElement>(
        'input[name="confirm"]'
    );

    if (!pw || !confirm) return;

    const rules = [
        {
            text: "8〜128文字",
            test: (v: string) =>
                v.length >= 8 && v.length <= 128
        },
        {
            text: "英字を1文字以上含む",
            test: (v: string) => /[A-Za-z]/.test(v)
        },
        {
            text: "数字を1文字以上含む",
            test: (v: string) => /[0-9]/.test(v)
        },
        {
            text: "半角英数字・記号のみ（空白なし）",
            test: (v: string) => /^[\x21-\x7E]+$/.test(v)
        }
    ];

    const list = document.createElement("ul");
    list.className = "password-rules";
    list.id = "password-rules";

    const items = rules.map(rule => {
        const li = document.createElement("li");
        li.textContent = "○ " + rule.text;
        list.appendChild(li);
        return li;
    });

    pw.insertAdjacentElement("afterend", list);

    const match = document.createElement("p");
    match.className = "password-match";
    match.id = "password-match";

    confirm.insertAdjacentElement("afterend", match);

    const result = document.createElement("p");
    result.className = "password-result";
    result.setAttribute("aria-live", "polite");

    match.insertAdjacentElement("afterend", result);

    pw.setAttribute("aria-describedby", list.id);
    confirm.setAttribute("aria-describedby", match.id);

    let submitted = false;

    const clearOldError = (field: HTMLInputElement) => {
        field.classList.remove("registration-invalid");

        field.parentElement
            ?.querySelectorAll(
                ":scope > .validation-warning:not([id])"
            )
            .forEach(el => el.remove());
    };

    const update = () => {
        const value = pw.value;

        rules.forEach((rule, i) => {
            const valid = rule.test(value);

            items[i].classList.toggle("passed", valid);

            items[i].textContent =
                (valid ? "✓ " : "○ ") + rule.text;
        });

        const passwordOK = rules.every(
            rule => rule.test(value)
        );

        const matched =
            value.length > 0 && value === confirm.value;

        match.classList.toggle("passed", matched);
        match.textContent =
            (matched ? "✓ " : "○ ") + "パスワードが一致";

        result.textContent = passwordOK && matched
            ? "✓ すべてのパスワード条件を満たしています。"
            : "";

        pw.classList.toggle(
            "password-rule-invalid",
            submitted && !passwordOK
        );

        confirm.classList.toggle(
            "password-rule-invalid",
            submitted && !matched
        );

        return { passwordOK, matched };
    };

    pw.addEventListener("input", () => {
        clearOldError(pw);
        update();
    });

    confirm.addEventListener("input", () => {
        clearOldError(confirm);
        update();
    });

    form.addEventListener("submit", event => {
        submitted = true;

        const state = update();

        if (!state.passwordOK || !state.matched) {
            event.preventDefault();

            if (!state.passwordOK) {
                pw.focus();
            } else {
                confirm.focus();
            }
        }
    });

    update();
})();
