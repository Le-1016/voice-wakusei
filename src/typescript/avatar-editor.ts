(() => {
    const form = document.querySelector<HTMLFormElement>("#avatar-form");
    const input = document.querySelector<HTMLInputElement>("#avatar-file");
    const dialog = document.querySelector<HTMLDialogElement>("#avatar-editor");
    const canvas = document.querySelector<HTMLCanvasElement>("#avatar-canvas");
    const slider = document.querySelector<HTMLInputElement>("#avatar-zoom");

    if (!form || !input || !dialog || !canvas || !slider) return;

    const ctx = canvas.getContext("2d");
    if (!ctx) return;

    const upload = document.querySelector<HTMLButtonElement>("#avatar-upload")!;
    const notice = document.querySelector<HTMLElement>("#avatar-editor-notice")!;
    const save = document.querySelector<HTMLButtonElement>("#avatar-save")!;

    const FRAME = 384;
    const CENTER = 256;

    let image: ImageBitmap | null = null;
    let scale = 1;
    let angle = 0;
    let x = 0;
    let y = 0;
    let prepared = false;
    let loading = 0;

    type Point = { x: number; y: number };
    const pointers = new Map<number, Point>();

    function dimensions() {
        if (!image) return { w: 1, h: 1 };

        return angle % 180 === 0
            ? { w: image.width, h: image.height }
            : { w: image.height, h: image.width };
    }

    function limits() {
        const { w, h } = dimensions();

        return {
            min: Math.min(FRAME / w, FRAME / h),
            cover: Math.max(FRAME / w, FRAME / h),
            max: Math.max(FRAME / w, FRAME / h) * 4
        };
    }

    function clampScale(value: number) {
        const { min, max } = limits();
        return Math.max(min, Math.min(max, value));
    }

    function constrainPosition() {
        const { w, h } = dimensions();

        const maxX = FRAME / 2 + w * scale / 2 - 8;
        const maxY = FRAME / 2 + h * scale / 2 - 8;

        x = Math.max(-maxX, Math.min(maxX, x));
        y = Math.max(-maxY, Math.min(maxY, y));
    }

    function syncSlider() {
        const { min, max } = limits();

        slider!.value = String(Math.round(
            Math.log(scale / min) /
            Math.log(max / min) * 1000
        ));
    }

    function drawImage(target: CanvasRenderingContext2D) {
        if (!image) return;

        target.save();
        target.translate(x, y);
        target.rotate(angle * Math.PI / 180);
        target.scale(scale, scale);

        target.imageSmoothingEnabled = true;
        target.imageSmoothingQuality = "high";

        target.drawImage(
            image,
            -image.width / 2,
            -image.height / 2
        );

        target.restore();
    }

    function render() {
        ctx!.clearRect(0, 0, 512, 512);

        ctx!.fillStyle = "#191b33";
        ctx!.fillRect(0, 0, 512, 512);

        ctx!.save();
        ctx!.translate(CENTER, CENTER);
        drawImage(ctx!);
        ctx!.restore();

        // 切り抜き枠の外側を暗くする
        ctx!.fillStyle = "rgba(0,0,0,0.75)";
        ctx!.fillRect(0, 0, 512, 64);
        ctx!.fillRect(0, 448, 512, 64);
        ctx!.fillRect(0, 64, 64, 384);
        ctx!.fillRect(448, 64, 64, 384);

        // 純赤の切り抜き枠
        ctx!.strokeStyle = "#a096f8";
        ctx!.lineWidth = 1;
        ctx!.strokeRect(63.5, 63.5, 385, 385);

        // 四隅の目印
        ctx!.strokeStyle = "#ffffff";
        ctx!.lineWidth = 4;

        for (const [cx, cy, dx, dy] of [
            [64, 64, 1, 1],
            [448, 64, -1, 1],
            [64, 448, 1, -1],
            [448, 448, -1, -1]
        ]) {
            ctx!.beginPath();
            ctx!.moveTo(cx + 18 * dx, cy);
            ctx!.lineTo(cx, cy);
            ctx!.lineTo(cx, cy + 18 * dy);
            ctx!.stroke();
        }

        syncSlider();
    }

    function reset() {
        angle = 0;
        x = 0;
        y = 0;
        scale = limits().cover;
        render();
    }

    function zoomAt(value: number, point: Point) {
        const next = clampScale(value);
        const ratio = next / scale;

        x = point.x - (point.x - x) * ratio;
        y = point.y - (point.y - y) * ratio;

        scale = next;
        constrainPosition();
        render();
    }

    function position(event: PointerEvent | WheelEvent): Point {
        const rect = canvas!.getBoundingClientRect();

        return {
            x: (event.clientX - rect.left) * 512 / rect.width - CENTER,
            y: (event.clientY - rect.top) * 512 / rect.height - CENTER
        };
    }

    // 写真選択後に編集画面を開く
    input.addEventListener("change", async () => {
        const file = input.files?.[0];
        if (!file) return;

        const ticket = ++loading;
        prepared = false;
        image?.close();
        image = null;
        pointers.clear();
        save.disabled = false;
        notice.textContent = "";

        if (file.size > 15 * 1024 * 1024) {
            notice.textContent = "15MB以下の写真を選択してください。";
            input.value = "";
            return;
        }

        try {
            const bitmap = await createImageBitmap(file);

            if (ticket !== loading) {
                bitmap.close();
                return;
            }

            if (bitmap.width * bitmap.height > 24000000) {
                bitmap.close();
                throw new Error("画像の解像度が大きすぎます。");
            }

            image = bitmap;

            reset();

            if (!dialog.open) dialog.showModal();

        } catch (error) {
            if (ticket !== loading) return;

            input.value = "";
            notice.textContent =
                error instanceof Error
                    ? error.message
                    : "画像を読み込めませんでした。";
        }
    });

    // ドラッグ・ピンチ操作
    canvas.addEventListener("pointerdown", event => {
        if (!image || pointers.size >= 2) return;

        event.preventDefault();

        pointers.set(event.pointerId, position(event));
        canvas.setPointerCapture(event.pointerId);
    });

    canvas.addEventListener("pointermove", event => {
        const previous = pointers.get(event.pointerId);
        if (!previous) return;

        const next = position(event);

        if (pointers.size === 1) {
            x += next.x - previous.x;
            y += next.y - previous.y;

            pointers.set(event.pointerId, next);

            constrainPosition();
            render();
            return;
        }

        const other = Array.from(pointers.entries())
            .find(([id]) => id !== event.pointerId)?.[1];

        if (!other) return;

        const oldDistance = Math.hypot(
            previous.x - other.x,
            previous.y - other.y
        );

        const newDistance = Math.hypot(
            next.x - other.x,
            next.y - other.y
        );

        const oldMiddle = {
            x: (previous.x + other.x) / 2,
            y: (previous.y + other.y) / 2
        };

        const newMiddle = {
            x: (next.x + other.x) / 2,
            y: (next.y + other.y) / 2
        };

        pointers.set(event.pointerId, next);

        if (oldDistance < 1) return;

        const nextScale = clampScale(
            scale * newDistance / oldDistance
        );

        const ratio = nextScale / scale;

        x = newMiddle.x - (oldMiddle.x - x) * ratio;
        y = newMiddle.y - (oldMiddle.y - y) * ratio;

        scale = nextScale;

        constrainPosition();
        render();
    });

    for (const event of [
        "pointerup",
        "pointercancel",
        "lostpointercapture"
    ]) {
        canvas.addEventListener(event, e => {
            pointers.delete((e as PointerEvent).pointerId);
        });
    }

    // マウスホイール
    canvas.addEventListener("wheel", event => {
        if (!image) return;

        event.preventDefault();

        zoomAt(
            scale * Math.exp(-event.deltaY * 0.002),
            position(event)
        );
    }, { passive: false });

    // 拡大・縮小スライダー
    slider.addEventListener("input", () => {
        const { min, max } = limits();

        zoomAt(
            min * Math.pow(max / min, Number(slider.value) / 1000),
            { x: 0, y: 0 }
        );
    });

    // 90度回転
    document.querySelector("#avatar-rotate")
        ?.addEventListener("click", () => {
            angle = (angle + 90) % 360;
            scale = clampScale(scale);

            constrainPosition();
            render();
        });

    // 画像全体を枠に収める
    document.querySelector("#avatar-fit")
        ?.addEventListener("click", () => {
            scale = limits().min;
            x = 0;
            y = 0;
            render();
        });

    document.querySelector("#avatar-reset")
        ?.addEventListener("click", reset);

    function cancel() {
        loading++;
        pointers.clear();

        image?.close();
        image = null;

        input!.value = "";
        prepared = false;
        save.disabled = false;

        dialog!.close();
    }

    document.querySelector("#avatar-cancel")
        ?.addEventListener("click", cancel);

    dialog.addEventListener("cancel", event => {
        event.preventDefault();
        cancel();
    });

    // 未編集画像の直接送信を防止
    form.addEventListener("submit", event => {
        if (event.submitter !== upload) return;
        if (prepared) return;

        event.preventDefault();

        if (image) {
            if (!dialog.open) dialog.showModal();
        } else {
            input.click();
        }
    });

    // 枠内の画像だけを256×256pxで登録
    save.addEventListener("click", () => {
        if (!image) return;

        const ticket = loading;
        save.disabled = true;

        const output = document.createElement("canvas");
        output.width = 256;
        output.height = 256;

        const out = output.getContext("2d");

        if (!out) {
            save.disabled = false;
            return;
        }

        out.fillStyle = "#191b33";
        out.fillRect(0, 0, 256, 256);

        out.translate(128, 128);
        out.scale(256 / FRAME, 256 / FRAME);

        drawImage(out);

        output.toBlob(blob => {
            if (ticket !== loading) return;
            save.disabled = false;

            if (!blob || !dialog.open) return;

            try {
                const file = new File(
                    [blob],
                    "avatar.png",
                    { type: "image/png" }
                );

                const transfer = new DataTransfer();
                transfer.items.add(file);

                input.files = transfer.files;

                prepared = true;

                form.requestSubmit(upload);

            } catch {
                notice.textContent = "画像を登録できませんでした。";
                dialog.close();
            }
        }, "image/png");
    });
})();
