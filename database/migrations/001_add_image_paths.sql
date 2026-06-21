USE glambook_db;

-- Stores the relative file path for a client's uploaded profile image.
ALTER TABLE client_profiles
    ADD COLUMN profile_image_path VARCHAR(255) NULL AFTER allergies_consent;

-- Stores the relative file path for a service image used in service listings.
ALTER TABLE services
    ADD COLUMN service_image_path VARCHAR(255) NULL AFTER service_name;

-- Stores the relative file path for a stylist's uploaded profile image.
ALTER TABLE stylist_profiles
    ADD COLUMN profile_image_path VARCHAR(255) NULL AFTER display_name;
