Feature: Review, Edit, dan Verifikasi Draf SOAP
  In order to make sure the medical record is accurate
  As a clinic doctor
  I want to review, correct, and verify the AI-generated SOAP draft

  Background:
    Given I am logged in as a doctor
    And a SOAP draft has been generated for my patient

  Scenario: Save Corrections to the SOAP Draft
    When I choose the ICD-10 code "J00" and change the Plan text
    And I press "Simpan Koreksi"
    Then I should see the message "Perubahan draf SOAP berhasil disimpan."
    And the SOAP draft should store the ICD-10 code "J00" and the new Plan text

  Scenario: Failed Save With Empty Section
    When I clear the Assessment text and press "Simpan Koreksi"
    Then I should see the message "Field ini wajib diisi."

  Scenario: Failed Save With Duplicate Medical Record Number
    When I change the No. RM to a number used by another patient and press "Simpan Koreksi"
    Then I should see the message "No. RM ini sudah dipakai pasien lain."

  Scenario: Verify the SOAP Draft
    When I press "Verifikasi SOAP" and confirm "Verifikasi"
    Then I should see the message "Draf SOAP berhasil diverifikasi oleh dokter."
    And the visit status should be "SOAP Terverifikasi"
    And the follow-up section should be open

  Scenario: Regenerate the Draft After Verification
    Given the SOAP draft has been verified
    When I press "Buat Ulang Draf AI" and confirm
    Then I should see the message "Draf SOAP berhasil dibuat ulang menggunakan OpenRouter AI."
    And the SOAP draft should no longer be verified

  Scenario: Another Doctor Cannot Edit the SOAP Draft
    Given another doctor at my hospital is logged in
    When that doctor saves corrections to my patient's SOAP draft
    Then they should receive a "403 Forbidden" response with "Kunjungan ini ditugaskan kepada dokter lain."
    And the SOAP draft should not be changed

  Scenario: ICD-10 Codes Outside the Catalog Are Discarded
    Given the AI suggests the ICD-10 codes "J00" and "ZZ9.99" for the transcript
    When the SOAP draft is generated
    Then the ICD-10 suggestions should contain "J00"
    And the ICD-10 suggestions should not contain "ZZ9.99"
