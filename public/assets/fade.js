// Fades things in and out by hand. MapLibre animates a change of a whole layer, but not of the
// note attached to a single parcel or unit ("feature state"), which is what a highlight is. So
// the highlight is a number between 0 and 1 kept in that note, and this helper moves it there
// a little with every frame.

/**
 * Looks after one highlight that at most one thing has at a time (the parcel under the mouse,
 * for example). The thing that has it rises to 1; whatever had it before sinks back to 0.
 * With a fast mouse several things are on their way down at once, each from where it got to.
 *
 * @param {number} durationMs how long the way from 0 to 1 takes
 * @param {(id: number, level: number) => void} apply called with every new level of a thing
 *
 * @returns {(id: number|null) => void} says who has the highlight now; null means nobody
 */
export function createFader(durationMs, apply) {
    // The level of everything that is not at 0.
    const levels = new Map();
    let lit = null;
    let lastTime = null;

    function step(time) {
        const change = (time - lastTime) / durationMs;
        let moving = false;

        for (const [id, level] of levels) {
            const target = id === lit ? 1 : 0;
            const next = target === 1 ? Math.min(1, level + change) : Math.max(0, level - change);

            if (next !== level) {
                apply(id, next);
            }

            if (next === 0) {
                levels.delete(id);
            } else {
                levels.set(id, next);
            }

            moving = moving || next !== target;
        }

        // When everything has arrived, the loop stops; the next change starts it again.
        lastTime = moving ? time : null;

        if (moving) {
            requestAnimationFrame(step);
        }
    }

    return (id) => {
        if (id === lit) {
            return;
        }

        lit = id;

        if (id !== null && !levels.has(id)) {
            levels.set(id, 0);
        }

        if (lastTime === null) {
            lastTime = performance.now();
            requestAnimationFrame(step);
        }
    };
}
