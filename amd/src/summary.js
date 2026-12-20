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
 * Shows the "Summary of attempt" inside the exam page. A browser ends the screen share on every page load, so the
 * normal move to the summary page (and back) made the student share the screen again each time. The answers are saved
 * by Moodle exactly as before; only the page stays open. Whenever something is not as expected, the browser simply
 * goes to the normal Moodle page.
 *
 * @module     quizaccess_tagproctoring/summary
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define("quizaccess_tagproctoring/summary", [], function() {

    var SUMMARY_PATH = '/mod/quiz/summary.php';
    var ATTEMPT_PATH = '/mod/quiz/attempt.php';
    var REQUEST_TIMEOUT = 30000;

    var form = null;
    var panel = null; // The summary on screen (null = the questions are shown).
    var busy = false;
    var pageNumber = '0';

    /**
     * Whether an address is the given Moodle page.
     *
     * @param {string} url Address.
     * @param {string} path End of the path.
     * @returns {boolean} True when it is.
     */
    function isPage(url, path) {
        return new URL(url, window.location.href).pathname.slice(-path.length) === path;
    }

    /**
     * Whether a submit of the exam form leads to the summary page (same rules as processattempt.php).
     *
     * @param {?HTMLElement} button Button that sent the form.
     * @returns {boolean} True for "Finish attempt".
     */
    function goesToSummary(button) {
        var name = button ? button.getAttribute('name') : '';
        if (form.elements.timeup.value !== '0') {
            return false;
        }
        if (name === 'next') {
            return form.elements.nextpage.value === '-1';
        }
        return !name && form.elements.thispage.value === '-1';
    }

    /**
     * Fetch a Moodle page, giving up after a while.
     *
     * @param {string} url Address.
     * @param {Object} options Fetch options.
     * @returns {Promise} Resolves with {url, doc}; rejects when the server refuses or does not answer.
     */
    function getPage(url, options) {
        var controller = new AbortController();
        var timer = setTimeout(function() {
            controller.abort();
        }, REQUEST_TIMEOUT);
        options.credentials = 'same-origin';
        options.signal = controller.signal;
        return fetch(url, options).then(function(response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.text().then(function(html) {
                clearTimeout(timer);
                return {url: response.url, html: html, doc: new DOMParser().parseFromString(html, 'text/html')};
            });
        }).catch(function(error) {
            clearTimeout(timer);
            throw error;
        });
    }

    /**
     * Moodle's answer autosave for this page, if it is on.
     *
     * @returns {?Object} The autosave object.
     */
    function autosave() {
        var object = window.M && window.M.mod_quiz && window.M.mod_quiz.autosave;
        return object && object.form ? object : null;
    }

    /**
     * Put the exam form and its timer back to work after Moodle's own submit handlers stopped them.
     *
     * @param {string} submitted Value of the "form submitted" mark: "true" = no "unsaved changes" warning.
     */
    function wakeForm(submitted) {
        form.querySelectorAll('input[type=submit]').forEach(function(input) {
            input.disabled = input.dataset.tagproctoringDisabled === '1';
        });
        form.dataset.formSubmitted = submitted;
        form.dataset.formDirty = 'false';
        var saver = autosave();
        if (saver) {
            saver.cancel_delay();
            saver.dirty = false;
            saver.save_hidden_field_values();
            if (saver.savefailures > 0) {
                // An autosave on its way was cancelled by the real save: the connection is fine.
                saver.savefailures = 0;
                document.getElementById('connection-error').style.display = 'none';
            }
        }
        var timer = window.M && window.M.mod_quiz && window.M.mod_quiz.timer;
        if (timer && timer.Y && timer.endtime) {
            timer.stop();
            timer.update();
        }
    }

    /**
     * Each saved answer gets a new sequence number; without it the next save from this page would be refused.
     * Also refreshes the saved/not answered marks.
     *
     * @param {Document} fresh The exam page as the server shows it now.
     */
    function refreshForm(fresh) {
        var freshForm = fresh.getElementById('responseform');
        var updates = [];
        form.querySelectorAll('input[name$=":sequencecheck"]').forEach(function(input) {
            var match = freshForm && freshForm.elements[input.name];
            if (!match) {
                throw new Error('Question missing: ' + input.name);
            }
            updates.push([input, match.value]);
        });
        if (!updates.length) {
            throw new Error('No questions found');
        }
        updates.forEach(function(update) {
            update[0].value = update[1];
        });
        form.querySelectorAll('.que[id]').forEach(function(question) {
            var now = question.querySelector('.info .state');
            var then = fresh.getElementById(question.id);
            then = then && then.querySelector('.info .state');
            if (now && then) {
                now.textContent = then.textContent;
            }
        });
        document.querySelectorAll('.qnbutton[id]').forEach(function(button) {
            var then = fresh.getElementById(button.id);
            if (then) {
                button.className = then.className;
                button.innerHTML = then.innerHTML;
            }
        });
    }

    /**
     * Back from the summary to the questions, on the same page.
     *
     * @param {string} hash Question to show ("#question-1-2"), or empty for the top.
     */
    function showQuestions(hash) {
        panel.remove();
        panel = null;
        form.hidden = false;
        wakeForm('false');
        var target = (hash && document.getElementById(hash.slice(1))) || form;
        target.setAttribute('tabindex', '-1');
        target.focus({preventScroll: true});
        target.style.scrollMarginTop = '120px';
        target.scrollIntoView({block: 'start'});
    }

    /**
     * Go to an exam address from the summary: on this page when the question is here, otherwise normally.
     *
     * @param {Event} e Event to stop when the question is on this page.
     * @param {string} address Exam page address.
     */
    function backTo(e, address) {
        var url = new URL(address, window.location.href);
        if ((url.searchParams.get('page') || '0') === pageNumber) {
            e.preventDefault();
            e.stopPropagation();
            showQuestions(url.hash);
        }
    }

    /**
     * Put the summary in place of the questions.
     *
     * @param {Object} page Summary page from getPage().
     * @returns {Function} Shows it. Throws (nothing changed yet) when the page is not the expected one.
     */
    function prepareSummary(page) {
        var main = page.doc.querySelector('[role="main"]');
        var finish = main && main.querySelector('#frm-finishattempt');
        var back = main && Array.prototype.find.call(main.querySelectorAll('form'), function(candidate) {
            return isPage(candidate.getAttribute('action'), ATTEMPT_PATH);
        });
        var unanswered = page.html.match(/mod_quiz\/submission_confirmation['"]\],\s*function\(amd\)\s*\{\s*amd\.init\((\d+)\)/);
        if (!finish || !back || !unanswered) {
            throw new Error('Unexpected summary page');
        }
        // The exam page already has the timer and the "Back" link.
        main.querySelectorAll('script, #quiz-timer-wrapper, .tertiary-navigation').forEach(function(node) {
            node.remove();
        });
        var node = document.createElement('div');
        node.id = 'tagproctoring-summary';
        while (main.firstChild) {
            node.appendChild(document.adoptNode(main.firstChild));
        }
        back.addEventListener('submit', function(e) {
            var page = back.elements.page ? back.elements.page.value : null;
            var url = new URL(back.getAttribute('action'), window.location.href);
            if (page !== null) {
                url.searchParams.set('page', page);
            }
            backTo(e, url.href);
        });
        node.addEventListener('click', function(e) {
            var link = e.target.closest('a[href]');
            if (link && isPage(link.href, ATTEMPT_PATH)) {
                backTo(e, link.href);
            }
        });
        return function() {
            form.querySelectorAll('audio, video').forEach(function(media) {
                media.pause();
            });
            form.hidden = true;
            form.parentNode.insertBefore(node, form);
            panel = node;
            wakeForm('true');
            // Moodle's own "Submit all your answers and finish?" question.
            require(['mod_quiz/submission_confirmation'], function(confirmation) {
                confirmation.init(parseInt(unanswered[1], 10));
            });
            var heading = node.querySelector('h3, h2') || node;
            heading.setAttribute('tabindex', '-1');
            heading.focus({preventScroll: true});
            node.style.scrollMarginTop = '120px'; // Below the exam status bar and Moodle's timer.
            node.scrollIntoView({block: 'start'});
        };
    }

    /**
     * Save the answers and show the summary without leaving the page.
     *
     * @param {?HTMLElement} button Button that sent the form.
     */
    function finishAttempt(button) {
        var saved = null;
        busy = true;
        form.setAttribute('aria-busy', 'true');
        form.inert = true; // Nothing typed while saving may be left out.
        if (window.tinyMCE && window.tinyMCE.triggerSave) {
            window.tinyMCE.triggerSave();
        }
        var data = new FormData(form);
        if (button && button.name) {
            data.append(button.name, button.value);
        }
        // The navigation block sends the form with the button name removed and the page set to -1; put both back.
        form.elements.thispage.value = pageNumber;
        if (button && !button.name) {
            button.name = 'next';
        }
        getPage(form.action, {method: 'POST', body: data}).then(function(page) {
            saved = page;
            if (!isPage(page.url, SUMMARY_PATH)) {
                throw new Error('Not the summary page');
            }
            var show = prepareSummary(page);
            return getPage(window.location.href.split('#')[0], {}).then(function(exam) {
                refreshForm(exam.doc);
                show();
                busy = false;
                form.inert = false;
                form.removeAttribute('aria-busy');
                return;
            });
        }).catch(function() {
            if (saved) {
                // The answers are saved: go where Moodle wanted to go.
                window.location.href = saved.url;
                return;
            }
            // Not known to be saved: send the form the normal way.
            data.forEach(function(value, name) {
                if (name === 'next' || name === 'thispage') {
                    var field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = name;
                    field.value = value;
                    form.appendChild(field);
                }
            });
            form.submit();
        });
    }

    /**
     * The exam form was sent, after Moodle's own handlers ran.
     *
     * @param {SubmitEvent} e Event.
     */
    function onSubmit(e) {
        if (e.target !== form || e.defaultPrevented || !goesToSummary(e.submitter)) {
            return;
        }
        e.preventDefault();
        if (!busy) {
            setTimeout(finishAttempt, 0, e.submitter);
        }
    }

    /**
     * Navigation block while the summary is shown (before Moodle's own handlers).
     *
     * @param {Event} e Click.
     */
    function onClick(e) {
        var link = panel && e.target.closest && e.target.closest('a.endtestlink, .qnbutton.thispage');
        if (!link) {
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
        if (!link.matches('a.endtestlink')) {
            showQuestions(link.hash);
        }
    }

    return {
        /** Start on the exam page; does nothing anywhere else. */
        init: function() {
            form = document.getElementById('responseform');
            if (!form || !isPage(window.location.href, ATTEMPT_PATH) || !form.elements.thispage || !form.elements.nextpage
                    || !form.elements.timeup || !window.fetch || !window.AbortController) {
                return;
            }
            pageNumber = form.elements.thispage.value;
            form.querySelectorAll('input[type=submit][disabled]').forEach(function(input) {
                input.dataset.tagproctoringDisabled = '1';
            });
            // Ready before the summary is shown, so "Submit all and finish" always asks first.
            require(['mod_quiz/submission_confirmation']);
            document.addEventListener('submit', onSubmit);
            document.addEventListener('click', onClick, true);
        }
    };
});
