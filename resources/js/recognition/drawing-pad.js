/**
 * A square drawing canvas: white background, dark round-cap strokes, undo and clear.
 *
 * Mouse, touch and pen all arrive as Pointer Events. One pointer draws at a time,
 * so a second finger or a resting palm can't start a stroke; while a pen is in
 * use, touch input is ignored (palm rejection). Stroke width is constant, like
 * the pen strokes the model was trained on.
 */
const PALM_REJECTION_MS = 1500;

export class DrawingPad {
    constructor(canvas, { lineWidth = 18, color = '#111111', onStrokeStart = () => {}, onStrokeEnd = () => {}, onChange = () => {} } = {}) {
        this.canvas = canvas;
        this.context = canvas.getContext('2d', { willReadFrequently: true });
        this.lineWidth = lineWidth;
        this.color = color;
        this.onStrokeStart = onStrokeStart;
        this.onStrokeEnd = onStrokeEnd;
        this.onChange = onChange;
        this.strokes = [];
        this.current = null;
        this.activePointer = null;
        this.lastPenAt = -Infinity;

        canvas.addEventListener('pointerdown', (event) => this.start(event));
        canvas.addEventListener('pointermove', (event) => this.move(event));
        canvas.addEventListener('pointerup', (event) => this.end(event));
        canvas.addEventListener('pointercancel', (event) => this.end(event));
        canvas.addEventListener('contextmenu', (event) => event.preventDefault());

        this.redraw();
    }

    get isEmpty() {
        return this.strokes.length === 0;
    }

    setLineWidth(width) {
        this.lineWidth = width;
    }

    undo() {
        this.strokes.pop();
        this.redraw();
        this.onChange();
    }

    clear() {
        this.strokes = [];
        this.current = null;
        this.activePointer = null;
        this.redraw();
        this.onChange();
    }

    /** The pixels as ImageData (opaque: white background). */
    imageData() {
        return this.context.getImageData(0, 0, this.canvas.width, this.canvas.height);
    }

    /** The drawing as a PNG Blob. */
    toBlob() {
        return new Promise((resolve) => this.canvas.toBlob(resolve, 'image/png'));
    }

    point(event) {
        const rect = this.canvas.getBoundingClientRect();

        return [
            ((event.clientX - rect.left) * this.canvas.width) / rect.width,
            ((event.clientY - rect.top) * this.canvas.height) / rect.height,
        ];
    }

    accepts(event) {
        if (this.activePointer !== null) {
            return false;
        }

        if (event.pointerType === 'mouse') {
            return event.button === 0;
        }

        if (event.pointerType === 'pen') {
            this.lastPenAt = event.timeStamp;

            return true;
        }

        return event.timeStamp - this.lastPenAt > PALM_REJECTION_MS && event.isPrimary;
    }

    start(event) {
        if (!this.accepts(event)) {
            return;
        }

        event.preventDefault();
        this.canvas.setPointerCapture(event.pointerId);
        this.activePointer = event.pointerId;
        this.current = { width: this.lineWidth, points: [this.point(event)] };
        this.strokes.push(this.current);
        this.drawStroke(this.current);
        this.onStrokeStart();
        this.onChange();
    }

    move(event) {
        if (event.pointerId !== this.activePointer || !this.current) {
            return;
        }

        event.preventDefault();

        if (event.pointerType === 'pen') {
            this.lastPenAt = event.timeStamp;
        }

        const events = event.getCoalescedEvents ? event.getCoalescedEvents() : [];

        for (const coalesced of events.length ? events : [event]) {
            this.current.points.push(this.point(coalesced));
        }

        this.redraw();
    }

    end(event) {
        if (event.pointerId !== this.activePointer) {
            return;
        }

        if (this.canvas.hasPointerCapture(event.pointerId)) {
            this.canvas.releasePointerCapture(event.pointerId);
        }

        this.activePointer = null;
        this.current = null;
        this.onStrokeEnd();
    }

    redraw() {
        const { context, canvas } = this;
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);

        for (const stroke of this.strokes) {
            this.drawStroke(stroke);
        }
    }

    drawStroke({ width, points }) {
        const context = this.context;
        context.strokeStyle = this.color;
        context.fillStyle = this.color;
        context.lineWidth = width;
        context.lineCap = 'round';
        context.lineJoin = 'round';

        if (points.length === 1) {
            context.beginPath();
            context.arc(points[0][0], points[0][1], width / 2, 0, Math.PI * 2);
            context.fill();

            return;
        }

        // Quadratic curves through the midpoints keep fast strokes smooth.
        context.beginPath();
        context.moveTo(points[0][0], points[0][1]);

        for (let i = 1; i < points.length - 1; i++) {
            const midX = (points[i][0] + points[i + 1][0]) / 2;
            const midY = (points[i][1] + points[i + 1][1]) / 2;
            context.quadraticCurveTo(points[i][0], points[i][1], midX, midY);
        }

        const last = points[points.length - 1];
        context.lineTo(last[0], last[1]);
        context.stroke();
    }
}
