@quizaccess @quizaccess_tagproctoring @javascript
Feature: The AI review changes the status of an attempt
  In order to look first at the attempts that need me
  As a teacher
  I need the status in the report to take into account what the AI saw, without the AI deciding for me

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |
    And the following "activities" exist:
      | activity | name | course | tagproctoring_enabled |
      | quiz     | Quiz | C1     | 1                     |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext   |
      | Test questions   | truefalse | TF1  | First question |
    And quiz "Quiz" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And user "student1" has attempted "Quiz" with responses:
      | slot | response |
      | 1    | True     |


  Scenario: While the AI is working the attempt is not called valid
    Given the AI review of "student1" on "Quiz" is "queued"
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "AI checking…" in the "Sam Student" "table_row"
    And "#tagrep-stat-checking-box" "css_element" should be visible
    And I should see "0" in the "#tagrep-stat-valid" "css_element"
    And I press "View Sessions"
    And I should see "AI checking…" in the ".tagrep-session-hd" "css_element"

  Scenario: A clean AI review leaves the attempt valid
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source | sourceref | status | people | faces | objects |
      | selfie | s.jpg     | done   | 1      | 1     |         |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "Valid" in the "Sam Student" "table_row"
    And "#tagrep-stat-checking-box" "css_element" should not be visible
    And I press "View Sessions"
    And I should not see "The AI has not checked this attempt."

  Scenario: A phone seen by the camera asks for a review, and the teacher has the last word
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source     | sourceref                    | status | people | faces | objects |
      | scanframe  | scan.webm#12                 | done   | 0      | 0     | phone   |
      | screenshot | faceaway_cam_1_1_1_aaaa.jpg  | done   | 2      | 2     |         |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I should see "Needs Review" in the "Sam Student" "table_row"
    And I should see "1" in the "#tagrep-stat-review" "css_element"
    And I press "View Sessions"
    And I should see "The AI saw: People: 2, Phone."
    When I press "Mark as Valid"
    And I click on "Yes" "button" in the "Confirm" "dialogue"
    Then I should see "Valid" in the ".tagrep-session-hd" "css_element"
    And I should not see "Needs Review" in the ".tagrep-session-hd" "css_element"
    # The totals follow without loading the page again.
    And I should see "0" in the "#tagrep-stat-review" "css_element"
    And I should see "1" in the "#tagrep-stat-valid" "css_element"
    And I reload the page
    And I should see "Valid" in the "Sam Student" "table_row"

  Scenario: A laptop, or a phone inside a screen capture, does not change the status
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source     | sourceref              | status | people | faces | objects |
      | selfie     | s.jpg                  | done   | 1      | 1     | laptop  |
      | screenshot | tabswitch_1_1_1_aa.jpg | done   | 3      | 3     | phone   |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "Valid" in the "Sam Student" "table_row"
    And I press "View Sessions"
    And I should see "2 to check"

  Scenario: A book counts only while it is in the list of flagged objects
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source | sourceref | status | people | faces | objects |
      | selfie | s.jpg     | done   | 1      | 1     | book    |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I should see "Needs Review" in the "Sam Student" "table_row"
    When the following config values are set as admin:
      | ai_flagged_objects | cell phone | quizaccess_tagproctoring |
    And I reload the page
    Then I should see "Valid" in the "Sam Student" "table_row"
    And I should see "0" in the "#tagrep-stat-review" "css_element"

  Scenario: The AI never lowers a high risk
    Given the proctoring monitor logged "screenshare" for "student1" on "Quiz"
    And the AI review of "student1" on "Quiz" is "done" with pictures:
      | source | sourceref | status | people | faces | objects |
      | selfie | s.jpg     | done   | 1      | 1     |         |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "Invalid" in the "Sam Student" "table_row"

  Scenario: The report says when the AI failed, or checked only some pictures
    Given the AI review of "student1" on "Quiz" is "failed"
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I should see "Valid" in the "Sam Student" "table_row"
    When I press "View Sessions"
    Then I should see "The AI has not checked this attempt."
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source | sourceref | status | people | faces | objects |
      | selfie | s.jpg     | done   | 1      | 1     |         |
      | selfie | t.jpg     | error  |        |       |         |
    When I reload the page
    And I press "View Sessions"
    Then I should see "The AI checked only 1 of 2 pictures."

  Scenario: The status changes by itself while the AI window is open
    Given the AI review of "student1" on "Quiz" is "running"
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    And I click on "AI review" "button"
    And I should see "This window updates by itself" in the "AI review (suggestions)" "dialogue"
    When the AI review of "student1" on "Quiz" is "done" with pictures:
      | source | sourceref | status | people | faces | objects |
      | selfie | s.jpg     | done   | 1      | 1     | book    |
    # The window asks for news every 10 seconds, as long as the step below waits.
    And I wait "6" seconds
    And I wait until "Pictures to check (1)" "text" exists
    And I click on "Close" "button" in the "AI review (suggestions)" "dialogue"
    Then I should see "Needs Review" in the ".tagrep-session-hd" "css_element"
    And I should see "1" in the "#tagrep-stat-review" "css_element"
    And "#tagrep-stat-checking-box" "css_element" should not be visible

  Scenario: The Grades page follows the same rule after a teacher reviewed the attempt
    Given the AI review of "student1" on "Quiz" is "done" with pictures:
      | source    | sourceref   | status | people | faces | objects |
      | scanframe | scan.webm#2 | done   | 0      | 0     | phone   |
    And the proctoring attempt of "student1" on "Quiz" is marked as reviewed
    And I am on the "Quiz" "mod_quiz > Grades report" page logged in as "teacher1"
    And I wait until "Needs Review" "text" exists
    And I should see "Needs Review" in the "Sam Student" "table_row"
    When the AI review of "student1" on "Quiz" is "running"
    And I reload the page
    And I wait until "AI checking…" "text" exists
    Then I should see "AI checking…" in the "Sam Student" "table_row"

  Scenario: Deleting the events keeps the status given by the room scan
    Given the room scan of "student1" on "Quiz" is suspicious
    And the proctoring monitor logged "multiplefaces" for "student1" on "Quiz"
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I should see "Invalid" in the "Sam Student" "table_row"
    And I press "View Sessions"
    When I press "Delete Events (1)"
    And I click on "Yes" "button" in the "Confirm" "dialogue"
    Then I should see "Needs Review" in the ".tagrep-session-hd" "css_element"
    And I should see "1" in the "#tagrep-stat-review" "css_element"

  Scenario: An administrator chooses that the AI runs only when a teacher asks
    Given I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    And I set the field "When to run the AI review" to "Only when a teacher asks"
    When I press "Save changes"
    Then the field "When to run the AI review" matches value "Only when a teacher asks"
