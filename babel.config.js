// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Babel configuration for the Jest suite.
 *
 * Moodle's AMD sources call the page's loader as require([...], callback). Inside
 * a Jest module that name means Node's own require, so such calls are pointed at
 * window.require, which the tests provide.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const pageLoader = ({types: t}) => ({
    visitor: {
        CallExpression(path) {
            const {callee, arguments: args} = path.node;
            if (t.isIdentifier(callee, {name: 'require'}) && t.isArrayExpression(args[0])) {
                path.node.callee = t.memberExpression(t.identifier('window'), t.identifier('require'));
            }
        },
    },
});

module.exports = {
    presets: [['@babel/preset-env', {targets: {node: 'current'}}]],
    plugins: [pageLoader],
};
