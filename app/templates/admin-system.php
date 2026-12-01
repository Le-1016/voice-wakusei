<section id="voice-system" class="voice-system">

    <h3>VOICE SYSTEM MONITOR</h3>

    <div class="vs-line">
        <span>HOST MONITORING / UBUNTU</span>
        <strong id="vs-state">CONNECTING</strong>
    </div>

    <div class="vs-panel">

        <div class="vs-line">
            <h4>CPU / PROCESSOR</h4>
            <strong id="vs-cpu">---</strong>
        </div>

        <canvas id="vs-cpu-graph"
            class="voice-system-graph"></canvas>

        <div id="vs-cores"></div>

        <p>LOAD AVERAGE: <span id="vs-load">---</span></p>
        <p>UPTIME: <span id="vs-uptime">---</span></p>

    </div>

    <div class="vs-grid">

        <div class="vs-panel">

            <h4>MEMORY / RAM</h4>

            <strong id="vs-ram">---</strong>

            <progress id="vs-ram-bar" max="100" value="0"></progress>

            <p>SWAP: <span id="vs-swap">---</span></p>

            <progress id="vs-swap-bar" max="100" value="0"></progress>

        </div>

        <div class="vs-panel">

            <h4>DISK / STORAGE</h4>

            <strong id="vs-disk">---</strong>

            <progress id="vs-disk-bar" max="100" value="0"></progress>

            <p>READ: <span id="vs-read">---</span></p>
            <p>WRITE: <span id="vs-write">---</span></p>

        </div>

    </div>

    <div class="vs-panel">

        <h4>NETWORK / TRAFFIC</h4>

        <p>INTERFACE: <span id="vs-interface">---</span></p>

        <div class="vs-line">
            <span>RX: <strong id="vs-rx">---</strong></span>
            <span>TX: <strong id="vs-tx">---</strong></span>
        </div>

        <canvas id="vs-net-graph"
            class="voice-system-graph"></canvas>

    </div>

    <div class="vs-panel">

        <h4>PROCESS MONITOR</h4>

        <div class="vs-table-wrap">
            <table class="vs-table">
                <thead>
                    <tr>
                        <th>PID</th>
                        <th>PROCESS</th>
                        <th>CPU%</th>
                        <th>RAM</th>
                    </tr>
                </thead>
                <tbody id="vs-processes"></tbody>
            </table>
        </div>

    </div>

    <div class="vs-panel">

        <h4>SERVICES</h4>
        <div id="vs-services"></div>

    </div>

    <p class="vs-caption">
        REFRESH: 1s / HISTORY: 120 SAMPLES<br>
        LAST UPDATE: <span id="vs-updated">---</span>
    </p>

</section>
