(() => {
    const canvas = document.createElement("canvas");

    canvas.id = "space-canvas";
    canvas.setAttribute("aria-hidden", "true");

    const context = canvas.getContext("2d");
    if (!context) return;

    const ctx: CanvasRenderingContext2D = context;

    document.body.prepend(canvas);

    // 星空の設定
    const STAR_COUNT = 2600;
    const SPEED = 0.032;
    const FPS = 30;
    const MAX_SIZE = 1.15;
    const BACKGROUND = "#020308";

    let width = 0;
    let height = 0;
    let last = 0;
    let frame = 0;

    const motion = window.matchMedia(
        "(prefers-reduced-motion: reduce)"
    );

    const stars = Array.from(
        { length: STAR_COUNT },
        () => ({
            x: Math.random() * 2 - 1,
            y: Math.random() * 2 - 1,
            z: 0.025 + Math.random() * 0.975,
            size: 0.25 + Math.random() * 0.65,
            opacity: 0.25 + Math.random() * 0.75
        })
    );

    function resize() {
        width = window.innerWidth;
        height = window.innerHeight;

        const dpr = Math.min(
            window.devicePixelRatio || 1,
            1.5
        );

        canvas.width = Math.round(width * dpr);
        canvas.height = Math.round(height * dpr);

        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

        draw(0);
    }

    function draw(delta: number) {
        ctx.globalAlpha = 1;
        ctx.fillStyle = BACKGROUND;
        ctx.fillRect(0, 0, width, height);

        ctx.fillStyle = "#EEEEFA";

        const cx = width / 2;
        const cy = height / 2;

        for (const star of stars) {

            // 宇宙空間を前進する動き
            star.z -= SPEED * delta;

            if (star.z <= 0.025) {
                star.x = Math.random() * 2 - 1;
                star.y = Math.random() * 2 - 1;
                star.z = 1;
            }

            // 立体座標を画面に投影
            const px = cx + star.x * width * 0.48 / star.z;
            const py = cy + star.y * height * 0.48 / star.z;

            if (
                px < 0 || px > width ||
                py < 0 || py > height
            ) continue;

            // 星を細かく表示
            const size = Math.min(
                MAX_SIZE,
                star.size * (0.55 + (1 - star.z) * 0.7)
            );

            ctx.globalAlpha = star.opacity * Math.min(
                1,
                (1 - star.z) * 3 + 0.15
            );

            ctx.beginPath();
            ctx.arc(px, py, size, 0, Math.PI * 2);
            ctx.fill();
        }

        ctx.globalAlpha = 1;
    }

    function animate(now: number) {
        frame = 0;

        if (document.hidden || motion.matches) return;

        if (now - last >= 1000 / FPS - 1) {
            const delta = Math.min(
                (now - last) / 1000,
                0.1
            );

            last = now;
            draw(delta);
        }

        frame = requestAnimationFrame(animate);
    }

    function refresh() {
        cancelAnimationFrame(frame);

        frame = 0;
        last = performance.now();

        if (!document.hidden && !motion.matches) {
            frame = requestAnimationFrame(animate);
        } else {
            draw(0);
        }
    }

    window.addEventListener("resize", resize);

    document.addEventListener(
        "visibilitychange",
        refresh
    );

    motion.addEventListener("change", refresh);

    resize();
    refresh();
})();
