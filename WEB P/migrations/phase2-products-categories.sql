-- Back up the database before running this migration.
-- Run once on an existing installation after reviewing the schema and currency.
ALTER TABLE categories
    ADD COLUMN description TEXT NULL,
    ADD COLUMN display_order INT NOT NULL DEFAULT 0,
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE products
    ADD COLUMN sample_key VARCHAR(64) NULL UNIQUE,
    ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD',
    ADD COLUMN gallery_images LONGTEXT NULL,
    ADD COLUMN warranty TEXT NULL,
    ADD COLUMN requirements TEXT NULL,
    ADD COLUMN status ENUM('draft','published') NOT NULL DEFAULT 'published',
    ADD COLUMN availability ENUM('available','out_of_stock','coming_soon') NOT NULL DEFAULT 'available',
    ADD COLUMN is_sample TINYINT(1) NOT NULL DEFAULT 0;

-- Preserve the existing public/hidden state and legacy USD storefront behavior.
UPDATE products
SET status=IF(is_active=1,'published','draft'),
    availability='available',
    is_sample=0;

INSERT IGNORE INTO categories(name,slug,description,display_order,is_active) VALUES
('3D Models','3d-models','3D models and assets.',110,1),
('3D Rooms & Interiors','3d-rooms-interiors','3D interior scenes and room assets.',10,1),
('3D Characters','3d-characters','3D character assets.',120,1),
('Environments & Assets','environments-assets','Environment and asset packs.',130,1),
('Materials & Textures','materials-textures','Materials and texture resources.',50,1),
('Software & Plugins','software-plugins','Creative software and plugins.',60,1),
('Graphic Templates','graphic-templates','Graphic design templates.',140,1),
('Digital Art','digital-art','Digital art products.',150,1),
('Custom 3D Services','custom-3d-services','Custom 3D creation services.',90,1);
