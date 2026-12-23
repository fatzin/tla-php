CREATE TABLE products (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    price DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    stock INT NOT NULL DEFAULT 0,
    UNIQUE KEY one_name (name)
);
CREATE TABLE sales (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    sold_at DATETIME NULL,
    CONSTRAINT sale_of FOREIGN KEY (product_id) REFERENCES products (id)
);
CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(120) NOT NULL,
    name VARCHAR(60) NOT NULL,
    password VARCHAR(255) NOT NULL,
    created_at DATETIME NULL,
    UNIQUE KEY one_email (email)
);
CREATE TABLE orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'open',
    total DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    version INT NOT NULL DEFAULT 1,
    created_at DATETIME NULL,
    updated_at DATETIME NULL,
    deleted_at DATETIME NULL,
    CONSTRAINT order_of FOREIGN KEY (user_id) REFERENCES users (id)
);
CREATE TABLE order_lines (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    amount INT NOT NULL,
    price DECIMAL(8, 2) NOT NULL,
    UNIQUE KEY one_line (order_id, product_id),
    CONSTRAINT line_of FOREIGN KEY (order_id) REFERENCES orders (id),
    CONSTRAINT line_with FOREIGN KEY (product_id) REFERENCES products (id)
);
