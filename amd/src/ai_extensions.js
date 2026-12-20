// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * AI browser extensions that are not allowed in the exam (1.0.24, build 2026121204).
 *
 * The wizard does not let the exam start while one of them is switched on; on the exam pages the monitor reports
 * it once per attempt ("aiextension"). The markers below were seen on the TEST site on 12 Dec 2026 with the
 * extension diagnostic ("extdiag"): Monica adds monica-id / monica-version to <body> and a #monica-content-root
 * widget; Sider adds a <chatgpt-sidebar> element. On 13 Dec 2026 Grammarly markers were observed
 * alongside the Superhuman Go side panel; block the extension because the panel leaves no page marker.
 * Extensions that only work in the browser's own side panel
 * (MaxAI, Gemini in Chrome) leave nothing on the page and cannot be seen here.
 *
 * @module     quizaccess_tagproctoring/ai_extensions
 * @copyright  2026 Andrei Toma
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define("quizaccess_tagproctoring/ai_extensions", [], function() {
    'use strict';

    var GRAMMARLY_SELECTOR = 'grammarly-desktop-integration, grammarly-extension, grammarly-popups, ' +
        'grammarly-mirror, grammarly-btn, [data-grammarly-shadow-root], [data-gr-ext-installed], ' +
        '[data-new-gr-c-s-check-loaded], [data-gr-c-s-loaded]';

    var EXTENSIONS = [
        {name: 'Monica', selector: '#monica-content-root, [monica-id], [monica-version]'},
        {name: 'Sider', selector: 'chatgpt-sidebar, chatgpt-sidebar-popups'},
        {name: 'Grammarly (Superhuman Go)', selector: GRAMMARLY_SELECTOR},
    ];

    return {
        writingToolSelector: GRAMMARLY_SELECTOR,
        /**
         * Names of the AI extensions found in a document.
         *
         * @param {Document} doc Page or frame document.
         * @returns {string[]} Extension names, empty when none is found.
         */
        found: function(doc) {
            if (!doc || !doc.querySelector) {
                return [];
            }
            return EXTENSIONS.filter(function(ext) {
                try {
                    return !!doc.querySelector(ext.selector);
                } catch (e) {
                    return false;
                }
            }).map(function(ext) {
                return ext.name;
            });
        }
    };
});
