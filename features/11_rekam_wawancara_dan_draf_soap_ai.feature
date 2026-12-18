Feature: Rekam Wawancara Klinis dan Draf SOAP Otomatis
  In order to avoid typing the medical record manually
  As a clinic doctor
  I want my interview to be transcribed and drafted into SOAP automatically

  Background:
    Given I am logged in as a doctor
    And I have started the interview session for a patient with recorded vital signs

  Scenario: Process Recording Into a SOAP Draft
    Given the live transcript contains the conversation about a 3-day productive cough
    When I press "Hentikan" and then "Proses Rekaman"
    Then the transcript should be saved
    And I should see the message "Draf SOAP berhasil dibuat. Silakan tinjau hasilnya sebelum melanjutkan."
    And I should see the Subjective, Objective, Assessment, and Plan sections filled in

  Scenario: Process Recording With Empty Transcript
    Given the live transcript is empty
    When I press "Proses Rekaman"
    Then I should see the message "Transkrip wawancara belum tersedia. Silakan lakukan rekaman terlebih dahulu."

  Scenario: AI Service Fails
    Given a previous SOAP draft exists for this visit
    And the OpenRouter service is unavailable
    When I press "Proses Rekaman"
    Then I should see a message starting with "Gagal menyusun Draf SOAP dengan AI:"
    And the transcript should remain saved
    And the previous SOAP draft should not be overwritten

  Scenario: Correct and Verify the Transcript
    Given the transcript is waiting for review
    When I change the speaker of the first segment to "Dokter" and press "Simpan Koreksi"
    And I press "Verifikasi Transkripsi"
    Then I should see the message "Transkripsi berhasil diverifikasi. Draf SOAP telah otomatis disusun."
