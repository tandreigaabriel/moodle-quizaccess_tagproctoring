@quizaccess @quizaccess_tagproctoring
Feature: AI review suggestions on the evidence page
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

  Scenario: A teacher sees the AI suggestions as text, with the teacher-decides notice
    Given the AI review of "student1" on "Quiz" saw a "phone" with the note "<b>phone</b> on the desk"
    And I log in as "teacher1"
    When I open the proctoring evidence of "student1" on "Quiz"
    Then I should see "AI review (suggestions)"
    And I should see "AI results are suggestions for the teacher, not a decision."
    And I should see "Images analysed: 1; errors: 0; status: Complete."
    And I should see "phone" in the "Screenshot: tabswitch_1.jpg" "table_row"
    And I should see "<b>phone</b> on the desk" in the "Screenshot: tabswitch_1.jpg" "table_row"

  Scenario: Without AI results the evidence page has no AI panel
    Given I log in as "teacher1"
    When I open the proctoring evidence of "student1" on "Quiz"
    Then I should not see "AI review (suggestions)"

  @javascript
  Scenario: A teacher opens the AI results from the proctoring report
    Given the AI review of "student1" on "Quiz" saw a "phone" with the note "<b>phone</b> on the desk"
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    When I click on "AI review" "button"
    Then I should see "Pictures to check (1)" in the "AI review (suggestions)" "dialogue"
    And I should see "Phone" in the "AI review (suggestions)" "dialogue"
    And I should see "<b>phone</b> on the desk" in the "AI review (suggestions)" "dialogue"
    # No AI service is connected any more: the results stay, but nothing can be started.
    And "Run again" "button" should not exist

  @javascript
  Scenario: A teacher starts the AI review of an attempt that was not analysed
    Given the following config values are set as admin:
      | aireview_enabled  | 1                      | quizaccess_tagproctoring |
      | aireview_endpoint | http://127.0.0.1:11434 | quizaccess_tagproctoring |
    And I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    And I should see "Not analysed yet"
    When I click on "AI review" "button"
    And I click on "Start AI review" "button" in the "AI review (suggestions)" "dialogue"
    Then I should see "This window updates by itself" in the "AI review (suggestions)" "dialogue"
    And I click on "Close" "button" in the "AI review (suggestions)" "dialogue"
    And I should see "In progress"

  @javascript
  Scenario: Without an AI service the report has no AI button
    Given I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    When I press "View Sessions"
    Then I should see "Teacher review"
    And "AI review" "button" should not exist
