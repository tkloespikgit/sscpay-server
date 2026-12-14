<script>
    window.filamentChartJsPlugins ??= [];
    window.filamentChartJsPlugins.push({
        id: 'dashboardTrend',

        beforeInit(chart, args, { decimalPlaces }) {
            if (decimalPlaces === undefined) return;

            const options = chart.config.options;
            const number = new Intl.NumberFormat(options.locale, {
                minimumFractionDigits: decimalPlaces,
                maximumFractionDigits: decimalPlaces,
            });

            options.scales.x.ticks.callback = function (value) {
                const labels = this.getLabels();
                const date = this.getLabelForValue(value);
                return labels[0]?.slice(0, 4) === labels.at(-1)?.slice(0, 4) ? date.slice(5) : date;
            };
            options.plugins.tooltip ??= {};
            options.plugins.tooltip.animation = false;
            options.plugins.tooltip.callbacks = {
                label: ({ dataset, parsed }) => dataset.label + ': ' + number.format(parsed.y),
            };
            options.transitions ??= {};
            options.transitions.active ??= {};
            options.transitions.active.animation = { duration: 0 };
        },

        beforeEvent(chart, { event, inChartArea, replay }, { decimalPlaces, detailMetric }) {
            if (decimalPlaces === undefined) return;
            if (replay) return false;

            const index = inChartArea && event.type !== 'mouseout'
                ? chart.scales.x.getValueForPixel(event.x)
                : -1;
            const date = chart.data.labels[index];
            if (detailMetric) {
                chart.canvas.style.cursor = date ? 'pointer' : '';
                if (date && event.type === 'click') {
                    chart.canvas.dispatchEvent(new CustomEvent('dashboard-order-detail', { bubbles: true, detail: { metric: detailMetric, date } }));
                }
            }

            for (const peer of Object.values(chart.constructor.instances)) {
                if (peer.config.options.plugins?.dashboardTrend?.decimalPlaces === undefined || !peer.chartArea) continue;

                const peerIndex = date === undefined ? -1 : peer.data.labels.indexOf(date);
                const pendingIndex = peer.data.datasets[0].data[peerIndex] === null ? peerIndex : null;
                const element = pendingIndex === null ? peer.getDatasetMeta(0).data[peerIndex] : null;
                const activeIndex = element ? peerIndex : undefined;

                if (peer.getActiveElements()[0]?.index === activeIndex && (peer.$dashboardPendingIndex ?? null) === pendingIndex) continue;

                const selection = element ? [{ datasetIndex: 0, index: peerIndex }] : [];
                peer.$dashboardPendingIndex = pendingIndex;
                peer.setActiveElements(selection);
                peer.tooltip?.setActiveElements(selection, element?.tooltipPosition() ?? { x: 0, y: 0 });
                peer.draw();
            }

            return false;
        },

        afterUpdate(chart, args, { decimalPlaces }) {
            if (decimalPlaces === undefined) return;

            chart.$dashboardPendingIndex = null;
            if (!chart.getActiveElements().length && !chart.tooltip?.getActiveElements().length) return;

            chart.setActiveElements([]);
            chart.tooltip?.setActiveElements([], { x: 0, y: 0 });
        },

        beforeDatasetsDraw(chart, args, { decimalPlaces }) {
            if (decimalPlaces === undefined) return;

            const { ctx, chartArea, scales, data } = chart;
            const width = chartArea.width / data.labels.length;
            ctx.save();
            ctx.fillStyle = 'rgba(245, 158, 11, .13)';
            data.datasets[0].data.forEach((value, index) => {
                if (value === null) {
                    ctx.fillRect(scales.x.getPixelForValue(index) - width / 2, chartArea.top, width, chartArea.height);
                }
            });
            ctx.restore();
        },

        afterDatasetsDraw(chart, args, { decimalPlaces, pending }) {
            if (decimalPlaces === undefined) return;

            const active = chart.getActiveElements()[0];
            const { ctx, chartArea } = chart;
            const data = chart.data.datasets[0].data;
            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'top';
            ctx.font = '11px system-ui';
            const width = chartArea.width / data.length;
            data.forEach((value, index) => {
                const x = chart.scales.x.getPixelForValue(index);
                if (value === null && width >= ctx.measureText(pending).width + 4) {
                    ctx.fillStyle = chart.options.color;
                    ctx.fillText(pending, x, chartArea.top + 4);
                }
                if (value === 0) {
                    ctx.fillStyle = chart.config.type === 'bar' ? '#6454cf' : '#198259';
                    ctx.beginPath();
                    ctx.arc(x, chart.scales.y.getPixelForValue(0) - 2, 2, 0, 2 * Math.PI);
                    ctx.fill();
                }
            });
            ctx.restore();
            if (chart.$dashboardPendingIndex != null) {
                const x = chart.scales.x.getPixelForValue(chart.$dashboardPendingIndex);
                ctx.save();
                ctx.font = '12px system-ui';
                const width = ctx.measureText(pending).width + 16;
                const left = Math.max(chartArea.left, Math.min(x - width / 2, chartArea.right - width));
                ctx.fillStyle = '#fef3c7';
                ctx.fillRect(left, chartArea.top + 2, width, 23);
                ctx.fillStyle = '#78350f';
                ctx.textBaseline = 'middle';
                ctx.fillText(pending, left + 8, chartArea.top + 14);
                ctx.restore();
            }
            if (!active) return;

            const x = active.element.x;
            ctx.save();
            ctx.strokeStyle = chart.options.scales.y.grid.color;
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(x, chartArea.top);
            ctx.lineTo(x, chartArea.bottom);
            ctx.stroke();
            ctx.restore();
        },
    });
</script>
