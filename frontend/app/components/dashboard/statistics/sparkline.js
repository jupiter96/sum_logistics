import Component from '@glimmer/component';

const WIDTH = 100;
const HEIGHT = 32;

/**
 * The trend inside a statistics tile: the period's values as a line with a faint fill, drawn
 * in a 100 × 32 box that stretches to the tile (the line keeps its width).
 */
export default class DashboardStatisticsSparklineComponent extends Component {
    get points() {
        const values = (this.args.values ?? []).map((value) => Number(value) || 0);
        if (values.length < 2) {
            return null;
        }

        const max = Math.max(...values);
        const min = Math.min(...values);
        const range = max - min || 1;
        // A flat series sits low in the box rather than on its edge.
        const y = (value) => (max === min ? HEIGHT * 0.75 : HEIGHT - 2 - ((value - min) / range) * (HEIGHT - 4));

        return values.map((value, index) => [(index / (values.length - 1)) * WIDTH, y(value)]);
    }

    get line() {
        return this.points?.map(([x, y], index) => `${index ? 'L' : 'M'}${x.toFixed(2)} ${y.toFixed(2)}`).join(' ');
    }

    get area() {
        return this.points ? `${this.line} L${WIDTH} ${HEIGHT} L0 ${HEIGHT} Z` : null;
    }

    get viewBox() {
        return `0 0 ${WIDTH} ${HEIGHT}`;
    }
}
